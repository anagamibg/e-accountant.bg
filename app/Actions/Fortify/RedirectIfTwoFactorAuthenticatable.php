<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\TwoFactorChallenge;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable as BaseRedirectIfTwoFactorAuthenticatable;

/**
 * Extends Fortify's step-1 2FA redirect to bind the pending guest session to
 * the user's current credential fingerprint and a short challenge lifetime.
 */
class RedirectIfTwoFactorAuthenticatable extends BaseRedirectIfTwoFactorAuthenticatable
{
    protected function twoFactorChallengeResponse($request, $user)
    {
        $response = parent::twoFactorChallengeResponse($request, $user);

        if ($user instanceof User) {
            TwoFactorChallenge::bind($request, $user);
        }

        return $response;
    }
}
