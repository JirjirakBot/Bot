<?php

use App\Http\Middleware\StartRequestBudget;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::group([], __DIR__.'/../routes/bot.php');
            Route::group([], __DIR__.'/../routes/payments.php');
            Route::group([], __DIR__.'/../routes/miniapp.php');
            Route::group([], __DIR__.'/../routes/api.php');
            Route::group([], __DIR__.'/../routes/links.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Whose X-Forwarded-* headers we believe — a security boundary, because request()->ip()
        // keys every rate limit in the app. Swapped for our own subclass rather than configured
        // here: this closure runs before the config repository exists, so the list has to be read
        // at request time. See App\Http\Middleware\TrustProxies.
        $middleware->replace(
            TrustProxies::class,
            App\Http\Middleware\TrustProxies::class,
        );
        // First, so the clock starts before anything else runs: outbound Telegram calls are held to
        // what is left of the request's time limit. See App\Support\RequestBudget.
        $middleware->prepend(StartRequestBudget::class);
        $middleware->append(App\Http\Middleware\SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
