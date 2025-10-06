<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Support\Impersonation;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController as FortifyAuthenticatedSessionController;

/**
 * Overrides Fortify's logout action so signing out during impersonation never
 * rotates the innocent target user's remember_token, while rotating the
 * impersonating superadmin's own remember_token so prior recaller cookies stop
 * working.
 */
class AuthenticatedSessionController extends FortifyAuthenticatedSessionController
{
    public function destroy(Request $request): LogoutResponse
    {
        if (! Impersonation::isActive($request)) {
            return parent::destroy($request);
        }

        $target = $request->user();
        $impersonator = Impersonation::resolveValidImpersonator($request);

        if ($impersonator !== null) {
            // Invalidate any superadmin remember-me cookies on other devices
            // without touching the impersonated target user's row.
            $impersonator->forceFill([
                'remember_token' => Str::random(60),
            ])->saveQuietly();
        } else {
            // Even if the impersonator was demoted mid-session (so
            // resolveValidImpersonator() returned null), rotate their remember
            // token if the session still holds their verified password hash.
            $this->rotateRevokedImpersonatorToken($request);
        }

        if ($impersonator !== null && $target instanceof User) {
            activity()
                ->causedBy($impersonator)
                ->performedOn($target)
                ->event('impersonation.stopped')
                ->withProperties([
                    'via' => 'logout',
                    'ip' => $request->ip(),
                ])
                ->log('Stopped impersonating user via logout');
        } elseif ($target instanceof User) {
            activity()
                ->causedBy($target)
                ->event('auth.logout')
                ->withProperties(Impersonation::auditProperties($request, [
                    'ip' => $request->ip(),
                ]))
                ->log('Signed out during impersonation');
        }

        // logoutCurrentDevice() clears the current session and browser recaller
        // without cycling the impersonated target user's DB remember_token.
        if ($this->guard instanceof SessionGuard) {
            $this->guard->logoutCurrentDevice();
        } else {
            Auth::guard('web')->logoutCurrentDevice();
        }

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return app(LogoutResponse::class);
    }

    /**
     * Rotates the remember_token of an impersonator who lost superadmin
     * standing mid-session (e.g. demotion) while the session still matches
     * their original password fingerprint.
     */
    private function rotateRevokedImpersonatorToken(Request $request): void
    {
        $impersonatorId = Impersonation::impersonatorId($request);
        $expectedHash = $request->session()->get(Impersonation::PASSWORD_HASH_KEY);

        if ($impersonatorId === null || ! is_string($expectedHash) || $expectedHash === '') {
            return;
        }

        $impersonator = User::query()->whereKey($impersonatorId)->first();

        if (
            $impersonator === null
            || $impersonator->remember_token === null
            || ! hash_equals($expectedHash, Impersonation::passwordFingerprint($impersonator))
        ) {
            return;
        }

        $impersonator->forceFill([
            'remember_token' => Str::random(60),
        ])->saveQuietly();
    }
}
