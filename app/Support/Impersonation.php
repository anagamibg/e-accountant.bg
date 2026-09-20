<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Shared contract for superadmin impersonation sessions.
 *
 * Impersonation lets a superadmin see the portal through another account's
 * eyes without ever signing in as them, carrying step-up confirmation across
 * identities, mutating their data, or outliving the superadmin's own standing.
 */
final class Impersonation
{
    public const SESSION_KEY = 'impersonator_id';

    public const PASSWORD_HASH_KEY = 'impersonator_password_hash';

    public const LOCALE_KEY = 'impersonation_locale';

    public static function isActive(Request $request): bool
    {
        return $request->hasSession() && $request->session()->has(self::SESSION_KEY);
    }

    public static function impersonatorId(Request $request): int|string|null
    {
        if (! self::isActive($request)) {
            return null;
        }

        $id = $request->session()->get(self::SESSION_KEY);

        return is_int($id) || is_string($id) ? $id : null;
    }

    /**
     * Keyed fingerprint of the impersonator's password hash, stored instead of
     * the raw bcrypt digest so a password reset revokes an active impersonation
     * session even though `sessions.user_id` holds the impersonated target.
     */
    public static function passwordFingerprint(User $user): string
    {
        return hash_hmac(
            'sha256',
            (string) $user->getAuthPassword(),
            (string) config('app.key'),
        );
    }

    /**
     * Returns the impersonating superadmin only if the account still exists,
     * is not soft-deleted, is active, is still a superadmin, and still matches
     * the password fingerprint bound when impersonation started.
     */
    public static function resolveValidImpersonator(Request $request): ?User
    {
        $impersonatorId = self::impersonatorId($request);

        if ($impersonatorId === null) {
            return null;
        }

        $impersonator = User::query()->whereKey($impersonatorId)->first();

        if (
            $impersonator === null
            || $impersonator->trashed()
            || ! $impersonator->is_active
            || ! $impersonator->isSuperadmin()
        ) {
            return null;
        }

        $expectedHash = $request->session()->get(self::PASSWORD_HASH_KEY);

        if (! is_string($expectedHash) || $expectedHash === '' || ! hash_equals($expectedHash, self::passwordFingerprint($impersonator))) {
            return null;
        }

        return $impersonator;
    }

    /**
     * Removes every session key tied to impersonation or step-up confirmation.
     */
    public static function clearSessionKeys(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget([
            self::SESSION_KEY,
            self::PASSWORD_HASH_KEY,
            self::LOCALE_KEY,
            'auth.password_confirmed_at',
        ]);

        CompanyReadAudit::forget($request);
    }

    /**
     * Ends the session cleanly and sends the browser back to the sign-in form.
     *
     * Uses logoutCurrentDevice() during impersonation so terminating a revoked
     * superadmin's session does not rotate the innocent target user's remember
     * token on their own devices.
     */
    public static function terminateSession(Request $request, ?string $status = null): RedirectResponse
    {
        if (self::isActive($request)) {
            Auth::guard('web')->logoutCurrentDevice();
        } else {
            Auth::guard('web')->logout();
        }

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();
        }

        $redirect = redirect()->route('login');

        return $status !== null ? $redirect->with('status', $status) : $redirect;
    }

    /**
     * Attaches impersonation attribution to read-only audit log properties
     * when the current request is being made by an impersonating superadmin.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function auditProperties(Request $request, array $properties = []): array
    {
        if (! self::isActive($request)) {
            return $properties;
        }

        return [
            ...$properties,
            'impersonating' => true,
            'impersonator_id' => self::impersonatorId($request),
        ];
    }
}
