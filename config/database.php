<?php

return [
    'default' => 'pgsql',
    'connections' => ['pgsql' => [
        'driver' => 'pgsql',
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => env('DB_PORT', '5432'),
        'database' => env('DB_DATABASE', 'streams'),
        'username' => env('DB_USERNAME', 'streams'),
        'password' => env('DB_PASSWORD', ''),
        'charset' => 'utf8',
        'prefix' => '',
    ]],
];
