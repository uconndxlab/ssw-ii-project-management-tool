<?php

namespace App\Support;

use Illuminate\Http\Request;

class PreviousPage
{
    /** The page this request came from, or Home when it came from another site. */
    public static function url(Request $request): string
    {
        $home = route('dashboard');
        $previous = url()->previous($home);
        $port = parse_url($previous, PHP_URL_PORT);
        $site = parse_url($previous, PHP_URL_HOST).($port ? ":{$port}" : '');

        return $site === $request->getHttpHost() ? $previous : $home;
    }
}
