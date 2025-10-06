<?php

namespace App\Http\Responses;

use App\Support\TwoFactorChallenge;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Clears any pending challenge state and Inertia's encrypted history key once
 * the second-factor challenge succeeds.
 */
class TwoFactorLoginResponse implements TwoFactorLoginResponseContract
{
    public function toResponse($request): Response
    {
        TwoFactorChallenge::clear($request);

        if ($request->hasSession()) {
            Inertia::clearHistory();
        }

        return $request->wantsJson()
            ? new JsonResponse('', 204)
            : redirect()->intended(Fortify::redirects('login'));
    }
}
