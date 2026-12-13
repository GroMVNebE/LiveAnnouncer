<?php

namespace App\Infrastructure\External;

use App\Application\Telegram;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class TelegramHttp implements Telegram
{
    public function verifyChannel(string $token, string $channel): array
    {
        $bot = $this->call($token, 'getMe');
        $chat = $this->call($token, 'getChat', ['chat_id' => $channel]);
        $member = $this->call($token, 'getChatMember', ['chat_id' => $chat['id'], 'user_id' => $bot['id']]);
        if ($chat['type'] !== 'channel' || $member['status'] !== 'administrator' || empty($member['can_post_messages'])) {
            throw new ProviderError('Добавьте бота администратором Telegram-канала с правом публикации.', 422);
        }

        return ['chat_id' => $chat['id'], 'bot_id' => $bot['id']];
    }

    public function send(string $token, int $chat, string $text): int
    {
        return $this->call($token, 'sendMessage', ['chat_id' => $chat, 'text' => $text])['message_id']
            ?? throw new ProviderError('Telegram не вернул идентификатор сообщения.');
    }

    public function edit(string $token, int $chat, int $message, string $text): void
    {
        $this->call($token, 'editMessageText', ['chat_id' => $chat, 'message_id' => $message, 'text' => $text]);
    }

    private function call(string $token, string $method, array $parameters = []): array
    {
        $http = Http::connectTimeout(3)->timeout(8);
        $proxy = config('services.telegram.proxy');
        if ($proxy) {
            if (!preg_match('~^socks5h://([a-zA-Z0-9._-]+|\[[a-fA-F0-9:]+\]):([0-9]{1,5})$~D', $proxy, $parts)
                || (int) $parts[2] < 1 || (int) $parts[2] > 65535 || !extension_loaded('curl')) {
                throw new ProviderError('Проверьте адрес прокси Telegram (socks5h://хост:порт) и наличие PHP cURL.', 422);
            }
            $user = (string) config('services.telegram.proxy_user');
            $password = (string) config('services.telegram.proxy_password');
            if ($user !== '' || $password !== '') {
                $proxy = sprintf('socks5h://%s:%s@%s:%s', rawurlencode($user), rawurlencode($password), $parts[1], $parts[2]);
            }
            $http->connectTimeout(6)->timeout(15)->withOptions(['proxy' => $proxy]);
        }
        try {
            $response = $http->post("https://api.telegram.org/bot{$token}/{$method}", $parameters);
        } catch (ConnectionException $error) {
            // The original exception can contain the bot token in the URL.
            preg_match('/cURL error (\d+)/', $error->getMessage(), $matches);
            $reason = isset($matches[1]) ? " (cURL {$matches[1]})" : '';
            throw new ProviderError("Telegram не подтвердил результат запроса {$method}{$reason}.");
        }
        $body = $response->json();
        if ($response->successful() && ($body['ok'] ?? false)) {
            return $body['result'] ?? [];
        }
        if ($method === 'editMessageText' && $response->status() === 400
            && str_contains($body['description'] ?? '', 'message is not modified')) {
            return [];
        }
        $status = $response->status();
        $message = "Telegram отклонил запрос {$method} (HTTP {$status}).";
        if (in_array($method, ['getMe', 'getChat', 'getChatMember'], true)) {
            $description = $body['description'] ?? null;
            if (is_string($description) && $description !== '') {
                $detail = str_replace($token, '[скрыто]', $description);
                $message .= ' '.mb_substr($detail, 0, 250);
            } elseif (!is_array($body)) {
                $message = "Запрос {$method} получил HTTP {$status} без JSON-ответа Telegram.";
            }
        }
        throw new ProviderError($message,
            $status >= 400 ? $status : 0, (int) ($body['parameters']['retry_after'] ?? 0));
    }
}
