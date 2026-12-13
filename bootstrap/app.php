<?php

use App\Infrastructure\External\ProviderError;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up',
        then: fn () => Route::post('/webhooks/twitch/eventsub', App\Http\WebhookController::class))
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['bot_token']);
        $exceptions->dontReport([ProviderError::class]);
        $exceptions->render(function (ProviderError $error, Request $request) {
            return $request->expectsJson()
                ? response()->json(['message' => $error->getMessage()], 502)
                : back()->withErrors(['integration' => $error->getMessage()]);
        });
        $exceptions->render(fn (Illuminate\Contracts\Cache\LockTimeoutException $error, Request $request) =>
            $request->is('webhooks/*') ? null : back()->withErrors(['integration' => 'Операция уже выполняется. Повторите через несколько секунд.']));
    })->create();
