<?php

return [
    'driver' => env('SESSION_DRIVER', 'database'),
    'lifetime' => 120,
    'cookie' => 'stream_schedule_session',
    'path' => '/',
    'secure' => str_starts_with(env('APP_URL', 'http://localhost:8080'), 'https://'),
    'http_only' => true,
    'same_site' => 'lax',
    'encrypt' => true,
];
