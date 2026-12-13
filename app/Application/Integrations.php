<?php

namespace App\Application;

use App\Infrastructure\External\ProviderError;
use App\Infrastructure\Persistence\Channel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class Integrations
{
    public function __construct(private Twitch $twitch, private Telegram $telegram)
    {
    }

    // Подключение интеграции с Twitch
    public function connectTwitch(Channel $channel, string $code): void
    {
        // Получаем токены для Twitch канала по переданному OAuth-коду
        $tokens = $this->twitch->exchange($code);
        // Получаем данные о владельце и правах токена
        $identity = $this->twitch->validate($tokens['access_token']);
        // Если владелец токена не подтверждён или нет разрешения на управление расписанием - сообщаем об ошибке
        if (!isset($identity['user_id']) || !in_array('channel:manage:schedule', $identity['scopes'] ?? [], true)) {
            throw new ProviderError('Twitch не подтвердил разрешение на управление расписанием', 403);
        }
        // Блокируем работу с токеном по айди канала (останавливает connectTwitch() и token())
        Cache::lock('twitch-auth:' . $channel->id, 60)->block(3, function () use ($channel, $identity, $tokens) {
            // Обновляем данные канала из БД
            $channel->refresh();
            // Если есть айди автора канала и оно не совпадает с айди пользователя на сайте - сообщаем об ошибке
            if ($channel->broadcaster_id && $channel->broadcaster_id !== $identity['user_id']) {
                throw new ProviderError('Подключите прежний Twitch-канал этой учётной записи', 409);
            }
            // Проверяем, что канал не привязан к другому пользователю
            if (Channel::where('broadcaster_id', $identity['user_id'])->whereKeyNot($channel->id)->exists()) {
                throw new ProviderError('Этот Twitch-канал уже подключён к другому кабинету', 409);
            }
            // Получаем данные Twitch-канала
            $account = $this->twitch->broadcaster($tokens['access_token'], $identity['user_id']);
            // Обновляем данные в БД и добавляем задачи на синхронизацию расписания и подписку на изменения статусов трансляции
            DB::transaction(function () use ($channel, $tokens, $account) {
                $channel->update([
                    'broadcaster_id' => $account['id'],
                    'twitch_login' => $account['login'],
                    'broadcaster_type' => $account['broadcaster_type'] ?? '',
                    'access_token' => $tokens['access_token'],
                    'refresh_token' => $tokens['refresh_token'],
                    'validated_at' => now(),
                    'next_sync_at' => now(),
                ]);
                ServiceJob::dispatch('sync', $channel->id);
                ServiceJob::dispatch('subscribe', $channel->id);
            });
        });
    }

    // Подключение интеграции с Телеграм
    public function connectTelegram(Channel $channel, string $token, string $target): void
    {
        // Получаем id бота и канала для публикации, проверяя их корректность
        $address = $this->telegram->verifyChannel($token, $target);
        // Проверяем, что бот и канал не привязаны к другому пользователю
        if (
            Channel::whereKeyNot($channel->id)->where(fn($q) => $q
                ->where('chat_id', $address['chat_id'])->orWhere('bot_id', $address['bot_id']))->exists()
        ) {
            throw new ProviderError('Бот или канал уже подключён к другому кабинету', 409);
        }
        // Добавляем к известным данным токен, полученный от пользователя
        $channel->update($address + ['bot_token' => $token]);
    }

    // Получение access-токена для Twitch (из БД или нового)
    public function token(Channel $channel, bool $forceValidation = false): string
    {
        // Блокируем работу с токеном по айди канала (останавливает connectTwitch() и token())
        return Cache::lock('twitch-auth:' . $channel->id, 60)->block(3, function () use ($channel, $forceValidation) {
            // Обновляем данные канала из БД
            $channel->refresh();
            // Проверяем наличие данных об access-токене
            if (!$channel->access_token) {
                throw new ProviderError('Подключите Twitch в настройках интеграций', 401);
            }
            // Если отключена принудительная проверка и последняя проверка была меньше часа назад - возвращаем прошлый токен
            if (!$forceValidation && $channel->validated_at?->greaterThan(now()->subHour())) {
                return $channel->access_token;
            }
            // Получаем данные о владельце и правах токена
            $identity = $this->twitch->validate($channel->access_token);
            $tokens = null;
            // Если нет данных о токене (access-токен был отклонён), но есть токен для обновления - обновляем токены и получаем данные
            if ($identity === null && $channel->refresh_token) {
                try {
                    $tokens = $this->twitch->refresh($channel->refresh_token);
                    $identity = $this->twitch->validate($tokens['access_token']);
                } catch (ProviderError $error) {
                    if (!in_array($error->status, [400, 401, 403], true)) {
                        throw $error;
                    }
                }
            }
            // Если владелец токена не совпадает с автором канала или токен не даёт права
            // Управлять расписанием - выводим сообщение об ошибке, обнуляя токены
            if (
                ($identity['user_id'] ?? null) !== $channel->broadcaster_id
                || !in_array('channel:manage:schedule', $identity['scopes'] ?? [], true)
            ) {
                $channel->update(['access_token' => null, 'refresh_token' => null, 'validated_at' => null]);
                throw new ProviderError('Доступ Twitch отозван. Подключите аккаунт повторно', 401);
            }
            // Сохраняем время проверки и актульные токены, если они были получены
            $channel->update(['validated_at' => now()] + ($tokens ? [
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
            ] : []));

            // Возвращаем access-токен
            return $channel->access_token;
        });
    }

    // Создание подписок на события Twitch-канала (начало/завершение трансляции)
    public function subscriptions(Channel $channel, bool $recheck = false): void
    {
        // Если нет данных об авторе канала или его аккаунт отключен на сайте - пропускаем действия
        if (!$channel->broadcaster_id || $channel->user->disabled) {
            return;
        }
        // Создаём недостающие подписки или пересоздаём обе
        foreach (['online', 'offline'] as $type) {
            $key = $type . '_subscription';
            if ($recheck || !$channel->$key) {
                $channel->update([$key => $this->twitch->subscribe($channel->broadcaster_id, 'stream.' . $type)]);
            }
        }
        // Если подписки были обновлены - логгируем изменение
        if ($channel->wasChanged()) {
            Activity::write($channel->id, 'EventSub', 'Подписки на события эфира зарегистрированы');
        }
    }
}
