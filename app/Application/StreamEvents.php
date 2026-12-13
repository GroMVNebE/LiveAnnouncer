<?php

namespace App\Application;

use App\Domain\Schedule;
use App\Infrastructure\Persistence\Channel;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class StreamEvents
{
    public function __construct(private Announcements $announcements, private Twitch $twitch)
    {
    }

    // Обработка события
    public function process(int $id): void
    {
        DB::transaction(function () use ($id) {
            // Блокируем обновление строки с событием в БД
            $row = DB::table('inbound_events')->where('id', $id)->lockForUpdate()->first();
            // Если строка с событием не найдена или оно уже было обработано - пропускаем обработку
            if (!$row || $row->processed_at) {
                return;
            }
            // Блокируем обновление строки канала
            $channel = Channel::whereKey($row->channel_id)->lockForUpdate()->firstOrFail();
            // Если учётная запись пользователя активна
            if (!$channel->user->disabled) {
                // Событие: трансляция запущена - запускаем обработку выхода в эфир
                if ($row->type === 'stream.online') {
                    $this->online($channel, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
                    // Иначе - обработку завершения трансляции
                } else {
                    $this->offline($channel->id, Carbon::parse($row->occurred_at));
                }
                Activity::write($channel->id, $row->type, 'Принято событие Twitch ' . $row->message_id . '.');
            }
            // Сохраняем время обработки события в БД
            DB::table('inbound_events')->where('id', $id)->update(['processed_at' => now()]);
        });
    }

    // Сохранение ссылки на запись трансляции
    public function archive(int $id): void
    {
        // Ищем данные о трансляции в БД
        $broadcast = DB::table('broadcasts')->find($id);
        // Если данных трансляции нет, ссылка на запись уже сохранена или у трансляции нет времени окончания
        // Пропускаем выполнение
        if (!$broadcast || $broadcast->vod_url || !$broadcast->finished_at) {
            return;
        }
        // Ищем данные канала в БД
        $channel = Channel::findOrFail($broadcast->channel_id);
        // Если учётная запись пользователя отключена - пропускаем выполнение
        if ($channel->user->disabled) {
            return;
        }
        // Находим ссылку на запись трансляции: если нашлась - сохраняем в БД
        if ($url = $this->twitch->archive($channel->broadcaster_id, $broadcast->stream_id)) {
            DB::transaction(function () use ($id, $url) {
                DB::table('broadcasts')->where('id', $id)->update(['vod_url' => $url]);
                $this->announcements->finish($id);
            });
        }
    }

    // Обработка начала трансляции
    private function online(Channel $channel, array $event): void
    {
        // Получаем время начала по UTC
        $start = Carbon::parse($event['started_at'])->utc();
        // Если данные трансляции уже есть в БД - пропускаем выполнение
        if (DB::table('broadcasts')->where('stream_id', $event['id'])->exists()) {
            return;
        }
        // Проверяем, что трансляция действительно началась, а не событие опоздало
        // Ищем запись о другой трансляции, начавшейся позже этой
        $later = DB::table('broadcasts')->where('channel_id', $channel->id)->where('started_at', '>', $start)
            ->orderBy('started_at')->first();
        // Ищем запись о конце трансляции во входящих событиях
        $recordedEnd = DB::table('inbound_events')->where('channel_id', $channel->id)->where('type', 'stream.offline')
            ->where('occurred_at', '>', $start)->whereNotNull('processed_at')
            ->orderBy('occurred_at')->value('occurred_at');
        // Собираем восстановленное время окончания трансляции (не позднее начала следующей трансляции)
        $historicalEnd = $recordedEnd ? Carbon::parse($recordedEnd) : ($later ? Carbon::parse($later->started_at) : null);
        if ($later && $historicalEnd->greaterThan(Carbon::parse($later->started_at))) {
            $historicalEnd = Carbon::parse($later->started_at);
        }
        // Если времени окончания трансляции нет - запускаем обработку завершения трансляции, чтобы завершить предыдущий эфир
        // На случай, если событие его завершения не было обработано
        if (!$historicalEnd) {
            $this->offline($channel->id, $start);
        }
        // Находим в расписании свободные ячейки эфиров в пределах часа от времени начала текущего
        // К которым ещё не привязана трансляция на Twitch
        // (Ищем подходящую ячейку, к которой можно привязать начавшуюся трансляцию)
        $slots = DB::table('occurrences')->where('channel_id', $channel->id)->where('cancelled', false)
            ->whereBetween('starts_at', [$start->copy()->subHour(), $start->copy()->addHour()])
            ->whereNotExists(fn($q) => $q->from('broadcasts')->whereColumn('occurrence_id', 'occurrences.id'))
            ->orderBy('starts_at')->orderBy('id')->get();
        // Выбираем ближайшую по времени ячейку
        $occurrence = Schedule::closest($slots, DateTimeImmutable::createFromInterface($start));
        // Создаём в БД запись о трансляции
        $id = DB::table('broadcasts')->insertGetId([
            'channel_id' => $channel->id,
            'occurrence_id' => $occurrence,
            'stream_id' => $event['id'],
            'started_at' => $start,
            'finished_at' => $historicalEnd,
        ]);
        // Если есть время завершения - сразу обрабатываем время завершения этой трансляции
        if ($historicalEnd) {
            if ($occurrence && DB::table('announcements')->where('occurrence_id', $occurrence)->exists()) {
                DB::table('announcements')->where('occurrence_id', $occurrence)->update(['broadcast_id' => $id]);
                $this->announcements->finish($id);
            }
            // Добавляем в очередь задачи на поиск ссылки на запись трансляции
            $this->findArchive($id);
            return;
        }
        // Выводим оповещение о выходе в эфир
        $this->announcements->live($channel->id, $occurrence, $id);
    }

    // Обработка завершения трансляции
    private function offline(int $channel, Carbon $at): void
    {
        // Находим ближайшую к переданному времени незавершённую трансляцию, начавшуюся раньше переданного времени
        $stream = DB::table('broadcasts')->where('channel_id', $channel)->whereNull('finished_at')
            ->where('started_at', '<', $at)->orderByDesc('started_at')->first();
        // Если нашли - обрабатываем завершение
        if ($stream) {
            DB::table('broadcasts')->where('id', $stream->id)->update(['finished_at' => $at]);
            $this->announcements->finish($stream->id);
            // Добавляем в очередь задачи на поиск ссылки на запись трансляции
            $this->findArchive($stream->id);
        }
    }

    // Добавление задачи на поиск ссылки на запись
    private function findArchive(int $id): void
    {
        // Ставим в очередь 3 задачи на сохранение ссылки на запись трансляции
        // С задержкой 1, 5 и 15 минут (на случай, если Twitch не сразу сформирует ссылку)
        foreach ([1, 5, 15] as $minutes) {
            ServiceJob::dispatch('archive', $id)->delay(now()->addMinutes($minutes));
        }
    }
}
