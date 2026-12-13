<?php

namespace App\Application;

interface Telegram
{
    public function verifyChannel(string $token, string $channel): array;
    public function send(string $token, int $chat, string $text): int;
    public function edit(string $token, int $chat, int $message, string $text): void;
}
