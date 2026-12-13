<?php

use App\Application\Announcements;
use App\Application\ServiceJob;
use App\Infrastructure\Persistence\Channel;
use App\Infrastructure\Persistence\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('streams:admin {email}', function () {
    $account = User::where('email', strtolower($this->argument('email')))->first();
    if (!$account) {
        $this->error('Сначала зарегистрируйте учётную запись в кабинете.');
        return 1;
    }
    $account->forceFill(['role' => 'admin', 'disabled' => false])->save();
    $this->info('Права администратора выданы.');
    return 0;
});

Artisan::command('streams:tick', function () {
    app(Announcements::class)->scan();
    Channel::whereHas('user', fn ($query) => $query->where('disabled', false))
        ->whereNotNull('broadcaster_id')->where('next_sync_at', '<=', now())
        ->eachById(function (Channel $channel) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($channel) {
                $claimed = Channel::whereKey($channel->id)->where('next_sync_at', '<=', now())
                    ->update(['next_sync_at' => now()->addMinutes(15)]);
                if ($claimed) {
                    ServiceJob::dispatch('sync', $channel->id);
                }
            });
        });
})->purpose('Проверить наступившие публикации и задачи синхронизации');

Artisan::command('streams:validate', function () {
    Channel::whereHas('user', fn ($query) => $query->where('disabled', false))
        ->whereNotNull('access_token')->eachById(fn (Channel $channel) => ServiceJob::dispatch('validate', $channel->id));
})->purpose('Проверить OAuth-сессии Twitch');

Schedule::command('streams:tick')->everyMinute()->withoutOverlapping(5);
Schedule::command('streams:validate')->hourly()->withoutOverlapping(5);
