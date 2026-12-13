<?php

namespace App\Application;

use App\Domain\AnnouncementState;
use App\Infrastructure\External\ProviderError;
use App\Infrastructure\Persistence\Channel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class Announcements
{
    public function __construct(private Telegram $telegram)
    {
    }

    // Поиск трансляций, для которых нужно отправить уведомление
    public function scan(): void
    {
        // Объединяем таблицу с расписаниями, каналами и пользователями
        DB::table('occurrences as o')->join('channels as c', 'c.id', '=', 'o.channel_id')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            // Проверяем, что задан токен, аккаунт пользователя активен и трансляция не отменена
            ->whereNotNull('c.bot_token')->where('u.disabled', false)->where('o.cancelled', false)
            // Проверяем, что плановое время трансляции не наступило
            ->where('o.starts_at', '>', now())
            // Проверяем, что пришло время отправки уведомления
            ->whereRaw('o.starts_at <= ?::timestamptz + make_interval(mins => u.lead_minutes)', [now()])
            // Проверяем, что уведомление ещё не создано
            ->whereNotExists(fn($q) => $q->from('announcements')->whereColumn('occurrence_id', 'o.id'))
            // Выбираем все столбцы расписания
            // Используя пачки по 100 строк проверяем, что можно создать запись для отправки уведомления
            ->select('o.*')->eachById(function ($slot) {
                DB::transaction(function () use ($slot) {
                    // Блокируем строку канала
                    DB::table('channels')->where('id', $slot->channel_id)->lockForUpdate()->first();
                    // Получаем последнюю версию записи
                    $current = DB::table('occurrences')->where('id', $slot->id)->first();
                    // Проверяем необходимые условия
                    if (
                        $current && !$current->cancelled && strtotime($current->starts_at) > now()->timestamp
                        && !DB::table('announcements')->where('occurrence_id', $slot->id)->exists()
                    ) {
                        // Создаём запись для отправки уведомления
                        $id = $this->create($slot->channel_id, $slot->id, null, AnnouncementState::Planned);
                        // Планируем отправку уведомления
                        $this->sendLater($id, 'post');
                    }
                });
            }, 100, 'o.id', 'id');
    }

    // Обработка начала трансляции
    public function live(int $channel, ?int $occurrence, int $broadcast): void
    {
        // Ищем анонс в БД
        $existing = $occurrence ? DB::table('announcements')->where('occurrence_id', $occurrence)->first() : null;
        // Если в БД есть данные об анонсе
        if ($existing) {
            // Меняем статус уведомления на "В эфире" и добавляем id трансляции
            DB::table('announcements')->where('id', $existing->id)->update([
                'state' => AnnouncementState::Live->value,
                'broadcast_id' => $broadcast,
            ]);
            // Если анонс был опубликован в ТГ - обновляем пост
            if ($existing->message_id) {
                ServiceJob::dispatch('edit', $existing->id);
                $this->sendLater($existing->id, 'start');
                // Если анонса в ТГ не было - создаём пост
            } else {
                $this->sendLater($existing->id, 'post');
            }
            // Если анонса в БД нет
        } else {
            // Создаём и отправляем уведомление о начале трансляции
            $id = $this->create($channel, $occurrence, $broadcast, AnnouncementState::Live);
            $this->sendLater($id, 'post');
        }
    }

    // Обработка завершения трансляции
    public function finish(int $broadcast): void
    {
        // Находим анонс трансляции
        $post = DB::table('announcements')->where('broadcast_id', $broadcast)->first();
        if ($post) {
            // Изменяем состояние уведомления на "Завершена" и редактируем пост в ТГ
            DB::table('announcements')->where('id', $post->id)->update(['state' => AnnouncementState::Finished->value]);
            ServiceJob::dispatch('edit', $post->id);
        }
    }

    // Обработка отмены трансляции
    public function cancel(int $occurrence): void
    {
        // Меняем статус уведомления на "Отменена"
        $this->changePlanned($occurrence, AnnouncementState::Planned, AnnouncementState::Cancelled);
    }

    // Обработка возобновления трансляции после отмены
    public function restore(int $occurrence): void
    {
        // Меняем статус уведомления на "Запланирована", получая старый анонс
        $post = $this->changePlanned($occurrence, AnnouncementState::Cancelled, AnnouncementState::Planned);
        // Если запись найдена, а пост - нет
        if ($post && !$post->message_id) {
            // Получаем данные предстоящей трансляции
            $slot = DB::table('occurrences')->find($occurrence);
            $lead = Channel::findOrFail($slot->channel_id)->user->lead_minutes;
            // Рассчитываем время для отправки уведомления
            $due = Carbon::parse($slot->starts_at)->subMinutes($lead);
            // Возвращаем пост в очередь на публикацию
            DB::table('deliveries')->where('announcement_id', $post->id)->where('status', 'skipped')
                ->where('kind', 'post')->update(['status' => 'pending', 'updated_at' => now()]);
            ServiceJob::dispatch('send', $post->id, 'post')->delay($due);
        }
    }

    // Обработка изменений данных запланированной трансляции
    public function changed(int $occurrence): void
    {
        // Получаем данные уведомления
        $post = DB::table('announcements')->where('occurrence_id', $occurrence)->first();
        if ($post && $post->state === AnnouncementState::Planned->value) {
            // Ставим в очередь обновление анонса
            ServiceJob::dispatch('edit', $post->id);
        }
    }

    // Отправка сообщения в ТГ (анонс)
    public function send(int $id, string $kind): void
    {
        // Блокируем пост по айди, чтобы не допустить одновременной отправки и изменения
        Cache::lock('telegram-post:' . $id, 110)->block(3, function () use ($id, $kind) {
            // Получаем уведомление, запланированное для отправки
            $delivery = DB::table('deliveries')->where('announcement_id', $id)->where('kind', $kind)->first();
            if (!$delivery) {
                return;
            }
            if ($delivery->status === 'sending') {
                $this->setDelivery($delivery->id, 'uncertain', 'Отправка прервалась без подтверждения.');
                return;
            }
            if ($delivery->status !== 'pending') {
                return;
            }
            // Получаем данные поста и канала
            $post = DB::table('announcements')->find($id);
            $channel = Channel::findOrFail($post->channel_id);
            if ($channel->user->disabled) {
                $this->setDelivery($delivery->id, 'skipped');
                return;
            }
            // Пропускаем пост для отменённой или завершённой трансляции
            // ИЛИ уведомление о старте, если эфир не идёт
            if (
                $kind === 'post' && in_array($post->state, ['cancelled', 'finished'], true)
                || $kind === 'start' && $post->state !== 'live'
            ) {
                $this->setDelivery($delivery->id, 'skipped');
                return;
            }
            // Если планируется отправлять основной пост
            if ($kind === 'post' && $post->state === 'planned' && $post->occurrence_id) {
                // Получаем данные предстоящей трансляции
                $slot = DB::table('occurrences')->find($post->occurrence_id);
                $start = Carbon::parse($slot->starts_at);
                // Если плановое время начала эфира прошло - помечаем анонс как пропущенный
                if ($start->isPast()) {
                    $this->setDelivery($delivery->id, 'skipped');
                    return;
                }
                // Если период отправки анонса ещё не наступил - откладываем отправку
                $due = $start->subMinutes($channel->user->lead_minutes);
                if ($due->isFuture()) {
                    ServiceJob::dispatch('send', $id, $kind)->delay($due);
                    return;
                }
            }
            // Если данные интеграции в ТГ некорректны - выводим сообщение об ошибке
            if (
                !$channel->bot_token || !$channel->chat_id
                || ($kind === 'start' && ((int) $post->bot_id !== (int) $channel->bot_id || (int) $post->chat_id !== (int) $channel->chat_id))
            ) {
                $this->setDelivery($delivery->id, 'failed', 'Проверьте правильность указания Telegram-канала и подключения бота');
                return;
            }
            // Получаем текст сообщения из шаблона и пытаемся отправить анонс в ТГ
            $text = $this->text($post, $channel, $kind === 'start' ? AnnouncementState::Live : null);
            $this->setDelivery($delivery->id, 'sending');
            try {
                $message = $this->telegram->send($channel->bot_token, (int) $channel->chat_id, $text);
            } catch (ProviderError $error) {
                if ($error->status === 429) {
                    $this->setDelivery($delivery->id, 'pending', $error->getMessage());
                    throw $error;
                }
                $this->setDelivery($delivery->id, $error->uncertain() ? 'uncertain' : 'failed', $error->getMessage());
                return;
            }
            // Фиксируем в БД успешную отправку
            DB::transaction(function () use ($delivery, $post, $kind, $channel, $message, $text) {
                if ($kind === 'post') {
                    DB::table('announcements')->where('id', $post->id)->update([
                        'chat_id' => $channel->chat_id,
                        'bot_id' => $channel->bot_id,
                        'message_id' => $message,
                        'applied_hash' => hash('sha256', $text),
                    ]);
                    ServiceJob::dispatch('edit', $post->id);
                }
                $this->setDelivery($delivery->id, 'sent');
            });
        });
    }

    // Редактирование сообщения в ТГ (основной пост)
    public function edit(int $id): void
    {
        // Блокируем пост по айди, чтобы не допустить одновременной отправки и редактирования
        Cache::lock('telegram-post:' . $id, 110)->block(3, function () use ($id) {
            // Получаем данные поста
            $post = DB::table('announcements')->find($id);
            if (!$post?->message_id) {
                return;
            }
            // Получаем данные канала
            $channel = Channel::findOrFail($post->channel_id);
            if ($channel->user->disabled) {
                return;
            }
            // Если интеграция в ТГ некорректна
            if (!$channel->bot_token || (int) $post->bot_id !== (int) $channel->bot_id) {
                Activity::write($channel->id, 'Telegram', 'Обнаружена ошибка в интеграции ТГ: исходное сообщение отправлено другим участником или нет токена бота');
                return;
            }
            // Получаем текст для отправки и проверяем, что он не совпадает с отправленным ранее
            $text = $this->text($post, $channel);
            $hash = hash('sha256', $text);
            if ($post->applied_hash === $hash) {
                return;
            }
            // Обновляем пост в ТГ и фиксируем действие в БД
            $this->telegram->edit($channel->bot_token, (int) $post->chat_id, (int) $post->message_id, $text);
            DB::table('announcements')->where('id', $id)->update(['applied_hash' => $hash]);
            Activity::write($channel->id, 'Telegram', 'Обновлён пост ' . $post->message_id . '.');
        });
    }

    // Попытка повторной отправки (ручной запуск)
    public function retry(Channel $channel, int $id): void
    {
        // Если нет подтверждения отправки сообщения - меняем статус и добавляем в очередь повторную отправку
        DB::transaction(function () use ($channel, $id) {
            $delivery = DB::table('deliveries')->where('deliveries.id', $id)
                ->whereIn('announcement_id', DB::table('announcements')->where('channel_id', $channel->id)->select('id'))
                ->lockForUpdate()->first();
            abort_unless($delivery && in_array($delivery->status, ['failed', 'uncertain'], true), 404);
            $this->setDelivery($id, 'pending');
            ServiceJob::dispatch('send', $delivery->announcement_id, $delivery->kind);
        });
    }

    // Пометка отправки неудавшейся
    public function exhausted(int $id, string $kind, string $error): void
    {
        // Если сообщение в очереди на отправку - меняем статус на "Неуспешно", указываем информацию об ошибке и дату обновления
        DB::table('deliveries')->where('announcement_id', $id)->where('kind', $kind)->where('status', 'pending')
            ->update(['status' => 'failed', 'error' => $error, 'updated_at' => now()]);
    }

    // Изменение поста о планировании трансляции (запланирована -> отменена | отменена -> запланирована)
    private function changePlanned(int $occurrence, AnnouncementState $previous, AnnouncementState $next): ?object
    {
        // Получаем информацию о посте
        $post = DB::table('announcements')->where('occurrence_id', $occurrence)->where('state', $previous->value)->first();
        if ($post) {
            // Обновляем состояние и добавляем в очередь редактирование
            DB::table('announcements')->where('id', $post->id)->update(['state' => $next->value]);
            ServiceJob::dispatch('edit', $post->id);
        }
        return $post;
    }

    // Создание анонса в БД
    private function create(int $channel, ?int $occurrence, ?int $broadcast, AnnouncementState $state): int
    {
        // Создаём запись для анонса в БД, используя переданные параметры, и возвращаем id новой записи
        return DB::table('announcements')->insertGetId([
            'channel_id' => $channel,
            'occurrence_id' => $occurrence,
            'broadcast_id' => $broadcast,
            'state' => $state->value,
        ]);
    }

    // Добавление в очередь задачи на отправку сообщения в ТГ
    private function sendLater(int $id, string $kind): void
    {
        $key = ['announcement_id' => $id, 'kind' => $kind];
        // Создаём в БД запись об отправке сообщения или обновляем существующую (для пропущенного анонса)
        if (
            DB::table('deliveries')->insertOrIgnore($key)
            || DB::table('deliveries')->where($key)->where('status', 'skipped')->update(['status' => 'pending', 'updated_at' => now()])
        ) {
            // Добавляем задачу на отправку в очередь
            ServiceJob::dispatch('send', $id, $kind);
        }
    }

    // Обновление состояния отправки
    private function setDelivery(int $id, string $status, ?string $error = null): void
    {
        DB::table('deliveries')->where('id', $id)->update(['status' => $status, 'error' => $error, 'updated_at' => now()]);
    }

    // Получение содержимого для сообщения
    private function text(object $post, Channel $channel, ?AnnouncementState $override = null): string
    {
        // Получаем данные о ячейке в расписании, трансляции и состоянии уведомления
        $slot = $post->occurrence_id ? DB::table('occurrences')->find($post->occurrence_id) : null;
        $stream = $post->broadcast_id ? DB::table('broadcasts')->find($post->broadcast_id) : null;
        $state = $override ?? AnnouncementState::from($post->state);
        // Возвращаем заполненный шаблон
        return $state->render($channel->user->templates ?? [], [
            '{title}' => $slot->title ?? 'Внеплановая трансляция',
            '{category}' => $slot->category_name ?? '',
            '{start}' => Carbon::parse($stream->started_at ?? $slot->starts_at ?? now())
                ->timezone($channel->user->timezone)->format('d.m.Y H:i T'),
            '{twitch}' => $channel->twitch_login ? 'https://www.twitch.tv/' . $channel->twitch_login : '',
            '{vod}' => $stream->vod_url ?? '',
        ]);
    }
}
