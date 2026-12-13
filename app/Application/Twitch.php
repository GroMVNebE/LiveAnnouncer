<?php

namespace App\Application;

interface Twitch
{
    public function authorizationUrl(string $state): string;
    public function exchange(string $code): array;
    public function refresh(string $token): array;
    public function validate(string $token): ?array;
    public function broadcaster(string $token, string $id): array;
    public function schedule(string $id, string $from, string $until): array;
    public function changeSchedule(string $token, string $broadcaster, string $method, ?string $segment, array $fields): ?array;
    public function subscribe(string $id, string $type): string;
    public function archive(string $id, string $streamId): ?string;
}
