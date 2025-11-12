<?php

namespace App\Listeners;

use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;

/**
 * Records failed second-factor guesses alongside failed sign-ins and failed
 * step-up password confirmations so brute-force attempts stay visible in the
 * audit trail.
 */
class RecordFailedTwoFactorChallenge
{
    public function handle(TwoFactorAuthenticationFailed $event): void
    {
        $user = $event->user;

        activity()
            ->causedBy($user)
            ->event('auth.two_factor_failed')
            ->withProperties([
                'email' => $user->email,
                'ip' => request()->ip(),
            ])
            ->log('Failed two-factor authentication attempt');
    }
}
