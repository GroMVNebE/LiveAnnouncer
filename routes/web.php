<?php

use App\Http\AccountController;
use App\Http\ActiveAccount;
use App\Http\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth', ['register' => false])->name('login');
    Route::view('/register', 'auth', ['register' => true])->name('register');
    Route::post('/login', [AccountController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/register', [AccountController::class, 'register'])->middleware('throttle:5,1');
});
Route::post('/logout', [AccountController::class, 'logout'])->middleware('auth');
Route::middleware(['auth', ActiveAccount::class])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('schedule');
    Route::post('/schedule', [DashboardController::class, 'saveLocal']);
    Route::get('/schedule/{slot}/edit', [DashboardController::class, 'edit'])->whereNumber('slot');
    Route::patch('/schedule/{slot}', [DashboardController::class, 'saveLocal'])->whereNumber('slot');
    Route::delete('/schedule/{slot}', [DashboardController::class, 'cancelLocal'])->whereNumber('slot');
    Route::post('/twitch/schedule/{action}/{slot?}', [DashboardController::class, 'remote'])->whereNumber('slot');
    Route::get('/integrations', [DashboardController::class, 'integrationPage'])->name('integrations');
    Route::get('/integrations/twitch/connect', [DashboardController::class, 'authorizeTwitch']);
    Route::get('/integrations/twitch/callback', [DashboardController::class, 'twitchCallback']);
    Route::post('/integrations/twitch/sync', [DashboardController::class, 'sync']);
    Route::post('/integrations/twitch/subscribe', [DashboardController::class, 'subscribe']);
    Route::post('/integrations/telegram', [DashboardController::class, 'telegram']);
    Route::get('/templates', [DashboardController::class, 'templates'])->name('templates');
    Route::post('/templates', [DashboardController::class, 'saveTemplates']);
    Route::get('/journal', [DashboardController::class, 'journal'])->name('journal');
    Route::post('/journal/{delivery}/retry', [DashboardController::class, 'retry'])->whereNumber('delivery');
    Route::get('/admin/users', [AccountController::class, 'users']);
    Route::post('/admin/users/{account}/toggle', [AccountController::class, 'toggle']);
});
