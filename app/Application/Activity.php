<?php

namespace App\Application;

use Illuminate\Support\Facades\DB;

final class Activity
{
    public static function write(int $channel, string $action, string $detail): void
    {
        DB::table('activity')->insert(['channel_id' => $channel, 'action' => $action, 'detail' => $detail]);
    }
}
