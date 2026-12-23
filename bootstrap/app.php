<?php

use App\Http\Controllers\Helper\LinkController;
use App\Http\Middleware\AuthenticateHelper;
use App\Http\Middleware\EnsureEmailIsAllowed;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // No session: a helper is known only by its token.
            Route::middleware(['throttle:300,1', AuthenticateHelper::class, SubstituteBindings::class])
                ->prefix('api/helper/v1')
                ->name('helper-api.')
                ->group(__DIR__.'/../routes/helper.php');

            // No token yet. The prefix keeps this limit apart from the one above.
            Route::post('api/helper/v1/link', LinkController::class)
                ->middleware('throttle:10,1,helper-link')
                ->name('helper-api.link');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            EnsureEmailIsAllowed::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
