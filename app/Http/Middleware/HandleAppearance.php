<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /** @var array<int, string> */
    private const ALLOWED = ['light', 'dark', 'system'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $cookie = $request->cookie('appearance');
        $appearance = is_string($cookie) && in_array($cookie, self::ALLOWED, true)
            ? $cookie
            : 'system';

        View::share('appearance', $appearance);

        return $next($request);
    }
}
