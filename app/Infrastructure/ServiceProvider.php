<?php

namespace App\Infrastructure;

use App\Application\Telegram;
use App\Application\Twitch;
use App\Infrastructure\External\TelegramHttp;
use App\Infrastructure\External\TwitchHttp;
use Illuminate\Support\Facades\URL;

final class ServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Twitch::class, TwitchHttp::class);
        $this->app->bind(Telegram::class, TelegramHttp::class);
    }

    public function boot(): void
    {
        if (str_starts_with(config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }
}
