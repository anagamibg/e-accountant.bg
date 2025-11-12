<?php

namespace App\Http\Middleware;

use App\Support\TwoFactorChallenge;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates that a pending Fortify two-factor challenge is still bound to an
 * active account whose credentials have not changed and has not expired.
 */
class EnsureValidTwoFactorChallenge
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('two-factor.login', 'two-factor.login.store')) {
            return $next($request);
        }

        // Let Fortify's guest middleware handle already-authenticated requests.
        if ($request->user() !== null) {
            return $next($request);
        }

        if (TwoFactorChallenge::resolveValidUser($request) !== null) {
            return $next($request);
        }

        TwoFactorChallenge::clear($request);

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return redirect()->route('login');
        }

        if ($request->wantsJson()) {
            throw ValidationException::withMessages([
                Fortify::username() => [__('auth.failed')],
            ]);
        }

        return redirect()
            ->route('login')
            ->withErrors([Fortify::username() => __('auth.failed')]);
    }
}
