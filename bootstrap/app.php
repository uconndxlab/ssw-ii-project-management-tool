<?php

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnsurePasswordResetEnabled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RecordRecentVisit;
use App\Http\Middleware\RedirectWithSeeOther;
use App\Http\Middleware\SecurityHeaders;
use App\Support\PreviousPage;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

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
        // A form sent from a page whose session has ended: go to the login page, or back to the form if signed in again.
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if ($response->getStatusCode() !== 419 || $request->expectsJson()) {
                return $response;
            }

            if ($request->header('HX-Request') === 'true') {
                $response->headers->set('HX-Refresh', 'true');

                return $response;
            }

            $page = PreviousPage::url($request);

            if (Auth::guest() && in_array('auth', $request->route()?->gatherMiddleware() ?? [], true)) {
                redirect()->setIntendedUrl($page);

                return redirect()->route('login');
            }

            $message = 'This page was open too long, so nothing was saved. Check it and try again.';
            $redirect = redirect($page)->withInput($request->except(['password', 'password_confirmation', 'current_password', 'token']));

            // The login and password pages show field errors only.
            return Auth::guest() ? $redirect->withErrors(['email' => $message]) : $redirect->with('error', $message);
        });
    })->create();
