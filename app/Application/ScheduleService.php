<?php

namespace App\Application;

use App\Infrastructure\External\ProviderError;
use App\Infrastructure\Persistence\Channel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ScheduleService
{
    public function __construct(private Twitch $twitch, private Integrations $integrations, private Announcements $announcements)
    {
    }

    // Импорт расписания из Twitch
    public function sync(Channel $channel): void
    {
        // Если есть айди автора канала и учётная запись пользователя не отключена
        if ($channel->broadcaster_id && !$channel->user->disabled) {
            // Блокируем изменения расписания для этого канала и запускаем импорт расписания
            Cache::lock('schedule:' . $channel->id, 180)->block(3, fn() => $this->import($channel));
        }
    }

    // Изменение расписания в Twitch и последующая синхронизация
    public function change(Channel $channel, string $action, ?object $slot, array $fields = []): void
    {
        // Блокируем изменения расписания для этого канала
        Cache::lock('schedule:' . $channel->id, 180)->block(3, function () use ($channel, $action, $slot, $fields) {
            // Получаем access-токен Twitch-канала
            $token = $this->integrations->token($channel);
            // Если указана ячейка расписания
            if ($slot) {
                // Получаем актуальную информацию о ячейке из БД
                $slot = DB::table('occurrences')->where('channel_id', $channel->id)->where('id', $slot->id)->first();
                // Если информации о ячейке больше нет, трансляция отменена или трансляция уже идёт/прошла - выводим сообщение об ошибке
                if (!$slot || $slot->cancelled || strtotime($slot->starts_at) <= now()->timestamp) {
                    throw new ProviderError('Выберите будущую активную запись расписания', 409);
                }
            }
            // Если нужно экспортировать на Twitch запись об одной ячейке, но есть внешний айди или автор не является компаньоном/партнёром Twitch
            // Выводим сообщение об ошибке
            if ($action === 'export' && ($slot?->external_id || !in_array($channel->broadcaster_type, ['affiliate', 'partner'], true))) {
                if ($slot?->external_id) {
                    throw new ProviderError('Информация о данной ячейке расписания уже есть на Twitch', 422);
                } else {
                    throw new ProviderError('Экспорт разовой записи доступен для Affiliate или Partner', 422);
                }
            }
            // Если требуется обновить, отменить или удалить ячейку из расписания, но отсутствует привязка записи к Twitch
            // Выводим сообщение об ошибке
            if (in_array($action, ['update', 'cancel', 'delete'], true) && !$slot?->external_id) {
                throw new ProviderError('Запись отсутсвует на Twitch', 422);
            }
            // Если требуется отменить ячейку расписания, но она является частью серии и запланирована не раньше, чем через 7 дней
            // Выводим сообщение об ошибке
            if ($action === 'cancel' && $slot->recurring && strtotime($slot->starts_at) > now()->addWeek()->timestamp) {
                throw new ProviderError('В еженедельной серии можно отменить только ближайший выпуск', 422);
            }
            // Выбираем подходящий HTTP-метод для выбранного действия
            $method = match ($action) {
                'export', 'series' => 'POST', 'update', 'cancel' => 'PATCH', 'delete' => 'DELETE',
            };
            // Если нужно отменить трансляцию в расписании, заменяем поля запроса на запрос отмены
            $fields = $action === 'cancel' ? ['is_canceled' => true] : $fields;
            // Отправляем сформированный запрос на Twitch
            try {
                $result = $this->twitch->changeSchedule($token, $channel->broadcaster_id, $method, $slot?->external_id, $fields);
            } catch (ProviderError $error) {
                // При ошибке авторизации сбрасываем запись о моменте валидации для проверки токена в дальнейшем
                if ($error->status === 401) {
                    $channel->update(['validated_at' => null]);
                }
                // Если результат действия неизвестен, ставим в очередь синхронизацию расписания и выводим сообщение с информацией
                if ($error->uncertain()) {
                    ServiceJob::dispatch('sync', $channel->id);
                    throw new ProviderError('Twitch не подтвердил запись. Проверьте расписание после синхронизации перед повтором');
                }
                throw $error;
            }
            // Если экспортировали информацию о ячейке расписания на Twitch
            // И всё прошло успешно (есть данные ячейки на Twitch) - обновляем данные записи на Twitch в БД
            if ($action === 'export' && isset($result['id'])) {
                DB::transaction(function () use ($channel, $slot, $result) {
                    $this->lockChannel($channel);
                    DB::table('occurrences')->where('id', $slot->id)->update(['external_id' => $result['id']]);
                    $this->saveSegment($channel, $result);
                });
            }
            // Логгируем успешное изменение расписания
            Activity::write($channel->id, 'Twitch', 'Twitch принял изменение расписания');
            // Синхронизируем расписание, имортируя актуальную версию из Twitch
            // Либо сразу, либо ставим в очередь в случае ошибки
            try {
                $this->import($channel);
            } catch (ProviderError) {
                ServiceJob::dispatch('sync', $channel->id);
                throw new ProviderError('Twitch принял изменение. Обновление локального расписания поставлено в очередь.', 502);
            }
        });
    }

    // Импорт расписания с Twitch в Эфир
    private function import(Channel $channel): void
    {
        // Получаем расписание на ближайшие 28 дней
        $from = now()->startOfSecond();
        $until = $from->copy()->addDays(28);
        $segments = $this->twitch->schedule($channel->broadcaster_id, $from->toIso8601String(), $until->toIso8601String());
        DB::transaction(function () use ($channel, $from, $until, $segments) {
            // Блокируем изменение текущего канала в БД
            $this->lockChannel($channel);
            // Сохраняем айди запланированных трансляций и обновляем данные в БД
            // Источник - Twitch
            $seen = [];
            foreach ($segments as $segment) {
                $this->saveSegment($channel, $segment);
                $seen[] = $segment['id'];
            }
            // Ищем в БД запланированные стримы, информации о которых нет на Twitch
            // И для каждого из них меняем статус на "Отменён"
            DB::table('occurrences')->where('channel_id', $channel->id)
                ->whereNotNull('external_id')->whereNotIn('external_id', $seen)->where('cancelled', false)
                ->where('starts_at', '>=', $from)->where('starts_at', '<', $until)
                ->orderBy('id')->eachById(function ($slot) {
                    DB::table('occurrences')->where('id', $slot->id)->update(['cancelled' => true]);
                    $this->announcements->cancel($slot->id);
                });
            // Назначаем следующую синхронизацию через 15 минут
            $channel->update(['next_sync_at' => now()->addMinutes(15)]);
            Activity::write($channel->id, 'Расписание', 'Выпусков получено из Twitch: ' . count($seen));
        });
    }

    // Блокировка изменений канала в БД
    private function lockChannel(Channel $channel): void
    {
        DB::table('channels')->where('id', $channel->id)->lockForUpdate()->first();
    }

    // Сохранение выпуска в БД
    private function saveSegment(Channel $channel, array $segment): void
    {
        // Сохраняем время начала и завершения трансляции (по UTC)
        $start = \Illuminate\Support\Carbon::parse($segment['start_time'])->utc();
        $end = \Illuminate\Support\Carbon::parse($segment['end_time'])->utc();
        // Проверяем, считается ли трансляция отменённой
        $cancelled = (bool) ($segment['cancelled'] ?? !empty($segment['canceled_until']));
        // Получаем запись об этой трансляции из БД
        $key = ['channel_id' => $channel->id, 'external_id' => $segment['id']];
        $previous = DB::table('occurrences')->where($key)->first();
        // Сохраняем в БД актуальную информацию
        DB::table('occurrences')->updateOrInsert($key, [
            'title' => $segment['title'] ?: 'Трансляция Twitch',
            'category_id' => $segment['category']['id'] ?? null,
            'category_name' => $segment['category']['name'] ?? null,
            'starts_at' => $start,
            'ends_at' => $end,
            'recurring' => (bool) $segment['is_recurring'],
            'cancelled' => $cancelled,
        ]);
        // Если в БД была запись и статус Отмены изменился
        // Обновляем анонс
        if ($previous && $cancelled !== $previous->cancelled) {
            $cancelled ? $this->announcements->cancel($previous->id) : $this->announcements->restore($previous->id);
        } elseif ( // Если поменялось название или время начала - обновляем анонс
            $previous && !$cancelled && ($previous->title !== $segment['title']
                || strtotime($previous->starts_at) !== $start->timestamp)
        ) {
            $this->announcements->changed($previous->id);
        }
    }
}
