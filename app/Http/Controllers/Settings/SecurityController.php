<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Support\Area;
use App\Support\Impersonation;
use App\Support\Platform;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * The password and the second factor.
 *
 * Nothing here is behind a password wall. Changing a password asks for the
 * current one, which is the check that matters; a separate screen asking for
 * it again before showing anything was a door in front of a door.
 */
class SecurityController extends Controller
{
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $impersonating = Impersonation::isActive($request);
        $canManageTwoFactor = Features::canManageTwoFactorAuthentication() && ! $impersonating;

        $props = [
            'canManageTwoFactor' => $canManageTwoFactor,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'links' => ['update' => Area::of($request)->route('user-password.update')],
        ];

        if ($canManageTwoFactor) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
            // Said on the screen rather than only in a toast at the moment of
            // the redirect: somebody sent here from their own companies has
            // to be able to read why they cannot get back to them.
            $props['twoFactorRequired'] = ! $request->user()->isClient()
                && Platform::requireTwoFactorForAdmins();
        }

        return Inertia::render('settings/security', $props);
    }

    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();

        $user->update([
            'password' => $request->password,
        ]);

        // Any outstanding reset/invitation token must not survive a password change.
        PasswordBroker::broker()->deleteToken($user);

        $this->endOtherSessions($request);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('settings.password_updated')]);

        return Referrer::back($request, Area::of($request)->route('security.edit'));
    }

    /**
     * Everywhere else this account is signed in stops being signed in.
     *
     * Changing a password is what somebody does when they think a session of
     * theirs was taken, and it is not an answer if the taken session keeps
     * working until it happens to time out. The superadmin's own path through
     * Superadmin\UserController::updatePassword does the same.
     *
     * Only the database driver keeps sessions where they can be found; with
     * any other driver the rows do not exist and nothing is deleted.
     */
    private function endOtherSessions(Request $request): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $request->user()->getKey())
            ->where('id', '!=', $request->session()->getId())
            ->delete();
    }
}
