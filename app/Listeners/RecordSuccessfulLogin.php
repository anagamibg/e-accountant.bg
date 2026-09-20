<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Stamps the account with the time and address of its last sign-in.
 *
 * The superadmin statistics are built from this, and it is the quickest way
 * to answer "has this client ever actually used the portal?".
 */
class RecordSuccessfulLogin
{
    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        // A deactivated account must never receive a sign-in stamp or an
        // auth.login audit row — even if a stale remember-me cookie resolved
        // it through SessionGuard::userFromRecaller() right before
        // EnsureAccountIsActive ejects the session.
        if (! $user->is_active) {
            return;
        }

        // Impersonation signs an account in without anybody having typed its
        // password, in both directions. Stamping it writes the superadmin's
        // address onto the customer, makes a client who has never opened the
        // portal look as though they had, and overwrites the superadmin's own
        // last sign-in on the way back — which is exactly the question this
        // stamp exists to answer.
        if ($this->isImpersonation()) {
            return;
        }

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => request()->ip(),
        ])->saveQuietly();

        activity()
            ->causedBy($user)
            ->event('auth.login')
            ->log('Signed in');
    }

    /**
     * The session still holds the superadmin who started the impersonation.
     *
     * Superadmin\UserController::impersonate writes the key before signing
     * the other account in, and ImpersonationController::destroy clears it
     * after signing the superadmin back in, so it is set for both events.
     */
    private function isImpersonation(): bool
    {
        $request = request();

        return $request->hasSession() && $request->session()->has('impersonator_id');
    }
}
