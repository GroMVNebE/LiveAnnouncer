<?php

namespace App\Application;

use App\Infrastructure\External\ProviderError;
use App\Infrastructure\Persistence\Channel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ServiceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $action, public int $target, public string $kind = '')
    {
    }

    // Обработка задачи
    public function handle(ScheduleService $schedule, Integrations $integrations, StreamEvents $streams, Announcements $posts): void
    {
        // Вызываем нужный метод в зависимости от задачи
        try {
            match ($this->action) {
                'sync' => $schedule->sync(Channel::findOrFail($this->target)),
                'subscribe' => $integrations->subscriptions(Channel::findOrFail($this->target), $this->kind === 'recheck'),
                'validate' => $integrations->token(Channel::findOrFail($this->target), forceValidation: true),
                'event' => $streams->process($this->target),
                'archive' => $streams->archive($this->target),
                'send' => $posts->send($this->target, $this->kind),
                'edit' => $posts->edit($this->target),
            };
            // Обрабатываем возникшую ошибку
        } catch (ProviderError $error) {
            // Если превысили лимит запросов - ставим в очередь повторное выполнение задачи через 30 секунд или больше, пока не достигнем лимита попыток
            if ($error->status === 429 && $this->attempts() < $this->tries) {
                $this->release(max(30, $error->retryAfter));
                return;
            }
            // Ошибки 400-499: Отмечаем задачу, как неудавшуюся
            if ($error->status >= 400 && $error->status < 500) {
                $this->fail($error);
                return;
            }
            // Другие ошибки: Передаём ошибку выше (обработчику очереди Laravel)
            throw $error;
        }
    }

    // Запись данных об ошибке
    public function failed(?Throwable $error): void
    {
        // Получаем сообщение об ошибке (если работаем с собственным классом) или создаём собственное
        $detail = $error instanceof ProviderError ? $error->getMessage() : 'Фоновая задача не выполнена';
        // Получаем id канала (разные сценарии в зависимости от задачи)
        $channel = match ($this->action) {
            'sync', 'subscribe', 'validate' => $this->target,
            'event' => DB::table('inbound_events')->where('id', $this->target)->value('channel_id'),
            'archive' => DB::table('broadcasts')->where('id', $this->target)->value('channel_id'),
            default => DB::table('announcements')->where('id', $this->target)->value('channel_id'),
        };
        // Если удалось найти канал - записываем лог с ошибкой
        if ($channel && Channel::whereKey($channel)->exists()) {
            Activity::write($channel, $this->action, $detail);
        }
        // Если требовалось отправить пост - помечаем отправку, как неудавшуюся
        if ($this->action === 'send') {
            app(Announcements::class)->exhausted($this->target, $this->kind, $detail);
        }
    }
}
