<?php

namespace App\Infrastructure\External;

use App\Application\Twitch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

final class TwitchHttp implements Twitch
{
    public function authorizationUrl(string $state): string
    {
        $this->credentials();

        return 'https://id.twitch.tv/oauth2/authorize?' . http_build_query([
            'client_id' => config('services.twitch.client_id'),
            'redirect_uri' => $this->url('/integrations/twitch/callback'),
            'response_type' => 'code',
            'scope' => 'channel:manage:schedule',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(string $code): array
    {
        return $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->url('/integrations/twitch/callback'),
        ]);
    }

    public function refresh(string $token): array
    {
        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $token]);
    }

    public function validate(string $token): ?array
    {
        $response = $this->request(fn() => Http::connectTimeout(3)->timeout(8)
            ->withToken($token, 'OAuth')->get('https://id.twitch.tv/oauth2/validate'));

        return $response->status() === 401 ? null : $this->json($response);
    }

    public function broadcaster(string $token, string $id): array
    {
        return $this->json($this->helix('GET', 'users', $token, ['id' => $id]))['data'][0]
            ?? throw new ProviderError('Twitch-канал не найден', 404);
    }

    public function schedule(string $id, string $from, string $until): array
    {
        $segments = [];
        $cursor = null;
        $seen = [];
        do {
            $response = $this->appHelix('GET', 'schedule', array_filter([
                'broadcaster_id' => $id,
                'start_time' => $from,
                'first' => 25,
                'after' => $cursor,
            ]));
            if ($response->status() === 404) {
                if ($cursor === null) {
                    return [];
                }
                throw new ProviderError('Расписание Twitch изменилось во время импорта.', 409);
            }
            $body = $this->json($response);
            if (!is_array($body['data']['segments'] ?? null)) {
                throw new ProviderError('Twitch вернул неполные данные расписания. Импорт отложен.', 502);
            }
            $vacation = $body['data']['vacation'] ?? null;
            foreach ($body['data']['segments'] as $segment) {
                $start = strtotime($segment['start_time']);
                if ($start >= strtotime($until)) {
                    return $segments;
                }
                $segment['cancelled'] = !empty($segment['canceled_until']) || ($vacation
                    && $start >= strtotime($vacation['start_time']) && $start < strtotime($vacation['end_time']));
                $segments[] = $segment;
            }
            $cursor = $body['pagination']['cursor'] ?? null;
            if ($cursor && isset($seen[$cursor])) {
                throw new ProviderError('Twitch вернул повторяющуюся страницу расписания.', 502);
            }
            $seen[$cursor] = true;
        } while ($cursor);

        return $segments;
    }

    public function changeSchedule(string $token, string $broadcaster, string $method, ?string $segment, array $fields): ?array
    {
        $response = $this->helix($method, 'schedule/segment', $token, array_filter([
            'broadcaster_id' => $broadcaster,
            'id' => $segment,
        ]), $fields);
        $data = $this->json($response);

        return $data['data']['segments'][0] ?? null;
    }

    public function subscribe(string $id, string $type): string
    {
        $callback = $this->url('/webhooks/twitch/eventsub');
        $secret = (string) config('services.twitch.eventsub_secret');
        if (!str_starts_with($callback, 'https://') || strlen($secret) < 10 || strlen($secret) > 100) {
            throw new ProviderError('Для EventSub задайте публичный HTTPS-адрес и секрет длиной 10–100 символов.', 422);
        }
        $result = $this->appHelix('POST', 'eventsub/subscriptions', json: [
            'type' => $type,
            'version' => '1',
            'condition' => ['broadcaster_user_id' => $id],
            'transport' => ['method' => 'webhook', 'callback' => $callback, 'secret' => $secret],
        ]);
        if ($result->status() !== 409) {
            return $this->json($result, "EventSub, создание {$type}")['data'][0]['id'];
        }
        $cursor = null;
        do {
            $page = $this->json($this->appHelix('GET', 'eventsub/subscriptions', array_filter([
                'user_id' => $id,
                'after' => $cursor,
            ])), "EventSub, поиск {$type}");
            foreach ($page['data'] ?? [] as $subscription) {
                if (
                    ($subscription['type'] ?? null) === $type
                    && ($subscription['condition']['broadcaster_user_id'] ?? null) === $id
                    && ($subscription['transport']['callback'] ?? null) === $callback
                    && in_array($subscription['status'], ['enabled', 'webhook_callback_verification_pending'], true)
                ) {
                    return $subscription['id'];
                }
            }
            $cursor = $page['pagination']['cursor'] ?? null;
        } while ($cursor);

        throw new ProviderError('Найдена конфликтующая подписка EventSub. Проверьте прежний callback в Twitch.', 409);
    }

    public function archive(string $id, string $streamId): ?string
    {
        $page = $this->json($this->appHelix('GET', 'videos', [
            'user_id' => $id,
            'type' => 'archive',
            'first' => 20,
        ]));
        foreach ($page['data'] ?? [] as $video) {
            if (
                ($video['stream_id'] ?? null) === $streamId && ($video['viewable'] ?? null) === 'public'
                && preg_match('~^https://www\.twitch\.tv/videos/\d+$~D', $video['url'] ?? '')
            ) {
                return $video['url'];
            }
        }

        return null;
    }

    private function url(string $path): string
    {
        return rtrim(config('app.url'), '/') . $path;
    }

    private function credentials(): void
    {
        if (!config('services.twitch.client_id') || !config('services.twitch.client_secret')) {
            throw new ProviderError('Задайте TWITCH_CLIENT_ID и TWITCH_CLIENT_SECRET.', 422);
        }
    }

    private function token(array $fields): array
    {
        $this->credentials();

        return $this->json($this->request(fn() => Http::asForm()->connectTimeout(3)->timeout(8)
            ->post('https://id.twitch.tv/oauth2/token', $fields + [
                'client_id' => config('services.twitch.client_id'),
                'client_secret' => config('services.twitch.client_secret'),
            ])), 'OAuth, ' . $fields['grant_type']);
    }

    private function appHelix(string $method, string $path, array $query = [], array $json = []): Response
    {
        $token = $this->appToken();
        $response = $this->helix($method, $path, $token, $query, $json);
        if ($response->status() !== 401) {
            return $response;
        }

        // Повторяем только отклонённый запрос и только один раз.
        return $this->helix($method, $path, $this->appToken($token), $query, $json);
    }

    private function appToken(?string $rejected = null): string
    {
        $key = 'twitch-app:' . config('services.twitch.client_id');
        if ($rejected === null && ($token = Cache::get($key))) {
            return Crypt::decryptString($token);
        }
        return Cache::lock($key . ':refresh', 20)->block(10, function () use ($key, $rejected) {
            // За время ожидания другой процесс мог уже обновить токен.
            if ($cached = Cache::get($key)) {
                $current = Crypt::decryptString($cached);
                if ($current !== $rejected) {
                    return $current;
                }
                Cache::forget($key);
            }
            $result = $this->token(['grant_type' => 'client_credentials']);
            Cache::put($key, Crypt::encryptString($result['access_token']), max(1, (int) $result['expires_in'] - 60));
            return $result['access_token'];
        });
    }

    private function helix(string $method, string $path, string $token, array $query = [], array $json = []): Response
    {
        return $this->request(fn() => Http::connectTimeout(3)->timeout(8)->acceptJson()->withToken($token)
            ->withHeaders(['Client-Id' => config('services.twitch.client_id')])
            ->send($method, 'https://api.twitch.tv/helix/' . $path, ['query' => $query] + ($json ? ['json' => $json] : [])));
    }

    private function request(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new ProviderError('Twitch недоступен. Проверьте соединение и состояние операции.');
        }
    }

    private function json(Response $response, string $operation = ''): array
    {
        if (!$response->successful()) {
            $status = $response->status();
            $context = $operation === '' ? '' : " ({$operation})";
            $hint = '';
            if ($status === 401) {
                $hint = match (strtolower((string) $response->json('message'))) {
                    'invalid client secret' => ' Проверьте TWITCH_CLIENT_SECRET.',
                    'invalid client id' => ' Проверьте TWITCH_CLIENT_ID.',
                    'invalid oauth token', 'invalid access token' => ' Twitch отклонил токен доступа.',
                    'client id and oauth token do not match' => ' Client ID не соответствует токену.',
                    default => '',
                };
            }
            throw new ProviderError("Twitch отклонил запрос{$context} (HTTP {$status}).{$hint}", $status);
        }

        return $response->status() === 204 ? [] : ($response->json() ?? []);
    }
}
