<?php

namespace App\Http\Responses;

use App\Support\TwoFactorChallenge;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Clears Inertia's encrypted history key on sign-in so a second user signing
 * into a shared tab after passive session expiry can never decrypt prior pages.
 */
class LoginResponse implements LoginResponseContract
{
    public function toResponse($request): Response
    {
        TwoFactorChallenge::clear($request);

        if ($request->hasSession()) {
            Inertia::clearHistory();
        }

        return $request->wantsJson()
            ? response()->json(['two_factor' => false])
            : redirect()->intended(Fortify::redirects('login'));
    }
}
