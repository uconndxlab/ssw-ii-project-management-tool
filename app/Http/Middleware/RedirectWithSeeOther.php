<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectWithSeeOther
{
    /**
     * Answer 303 instead of 302 after a delete or update. A script's fetch repeats the DELETE, PUT or PATCH
     * on the page a 302 points to, but always opens a 303 with GET.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_FOUND && in_array($request->method(), ['DELETE', 'PUT', 'PATCH'], true)) {
            $response->setStatusCode(Response::HTTP_SEE_OTHER);
        }

        return $response;
    }
}
