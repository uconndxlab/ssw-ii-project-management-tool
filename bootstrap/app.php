<?php

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnsurePasswordResetEnabled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RecordRecentVisit;
use App\Http\Middleware\RedirectWithSeeOther;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First, so it also sees redirects made for errors in the middleware after it.
        $middleware->web(prepend: RedirectWithSeeOther::class, append: [
            SecurityHeaders::class,
            RecordRecentVisit::class,
        ]);

        $middleware->alias([
            'auth' => Authenticate::class,
            'active' => EnsureUserIsActive::class,
            'password-reset-enabled' => EnsurePasswordResetEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
