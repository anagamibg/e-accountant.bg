<?php

namespace App\Http\Middleware;

use App\Support\Emails;
use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Email verification, but only when the firm wants it.
 *
 * Accounts are created by a superadmin and activated through an invitation
 * link sent to the address, which already proves the person can read that
 * inbox. A second confirmation step is therefore optional here, and it is off
 * by default: with it on, a mislaid invitation leaves a client locked out
 * with no way to ask for help from inside the portal. It is also ignored
 * while the platform mail switch is off, since nothing could arrive anyway.
 */
class EnsureEmailIsVerifiedIfRequired
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Emails::verificationRequired()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return $request->expectsJson()
                ? abort(403, 'Your email address is not verified.')
                : redirect()->route('verification.notice');
        }

        return $next($request);
    }
}
