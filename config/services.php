<?php

return [
    'twitch' => [
        'client_id' => env('TWITCH_CLIENT_ID'),
        'client_secret' => env('TWITCH_CLIENT_SECRET'),
        'eventsub_secret' => env('TWITCH_EVENTSUB_SECRET'),
    ],
    'telegram' => [
        'proxy' => env('TELEGRAM_PROXY'),
        'proxy_user' => env('TELEGRAM_PROXY_USER'),
        'proxy_password' => env('TELEGRAM_PROXY_PASSWORD'),
    ],
];
