<?php

namespace App\Http\Middleware;

use App\Support\PreviousPage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class Authenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            return $next($request);
        }

        // Reloads the whole page, which then comes back here; a redirect would put the login form inside the page.
        if ($request->header('HX-Request') === 'true') {
            return response('', Response::HTTP_UNAUTHORIZED, ['HX-Refresh' => 'true']);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'You were signed out.'], Response::HTTP_UNAUTHORIZED);
        }

        // Signing in returns to this page, or to the page that sent the form or had the download link.
        $isPage = $request->isMethod('GET') && ! $request->routeIs('*.download');
        redirect()->setIntendedUrl($isPage ? $request->fullUrl() : PreviousPage::url($request));

        return redirect()->route('login');
    }
}
