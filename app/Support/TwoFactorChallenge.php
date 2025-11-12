<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Binds a pending Fortify two-factor challenge to the account's live standing,
 * password hash, two-factor secret, and a short lifetime.
 *
 * Fortify keeps pending challenges in a guest session (sessions.user_id = NULL),
 * so WHERE user_id = ? session purges miss them. Binding the challenge to an
 * HMAC fingerprint and expiry ensures a password change, reset, deactivation,
 * soft-delete, or 2FA reset immediately invalidates any in-flight challenge.
 */
final class TwoFactorChallenge
{
    public const PASSWORD_HASH_KEY = 'login.password_hash';

    public const EXPIRES_AT_KEY = 'login.expires_at';

    public const TTL_SECONDS = 600;

    /**
     * Domain-separated HMAC of the user's current password hash and 2FA secret.
     */
    public static function fingerprint(User $user): string
    {
        return hash_hmac(
            'sha256',
            'two-factor-challenge|'.(string) $user->getAuthPassword().'|'.(string) $user->two_factor_secret,
            (string) config('app.key'),
        );
    }

    /**
     * Stamps the current guest session with the challenge fingerprint and TTL.
     */
    public static function bind(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->put([
            self::PASSWORD_HASH_KEY => self::fingerprint($user),
            self::EXPIRES_AT_KEY => now()->addSeconds(self::TTL_SECONDS)->getTimestamp(),
        ]);
    }

    /**
     * Removes every session key associated with a pending 2FA challenge.
     */
    public static function clear(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget([
            'login.id',
            'login.remember',
            self::PASSWORD_HASH_KEY,
            self::EXPIRES_AT_KEY,
        ]);
    }

    /**
     * Returns the challenged user only if the session holds a non-expired,
     * fingerprint-bound challenge for an active, non-trashed account with
     * confirmed two-factor authentication.
     */
    public static function resolveValidUser(Request $request): ?User
    {
        if (! $request->hasSession() || ! $request->session()->has('login.id')) {
            return null;
        }

        $expiresAt = $request->session()->get(self::EXPIRES_AT_KEY);

        if (! is_int($expiresAt) || now()->getTimestamp() > $expiresAt) {
            return null;
        }

        $expectedHash = $request->session()->get(self::PASSWORD_HASH_KEY);

        if (! is_string($expectedHash) || $expectedHash === '') {
            return null;
        }

        $id = $request->session()->get('login.id');

        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        $user = User::query()->whereKey($id)->first();

        if (
            $user === null
            || $user->trashed()
            || ! $user->is_active
            || ! $user->hasTwoFactorEnabled()
        ) {
            return null;
        }

        if (! hash_equals($expectedHash, self::fingerprint($user))) {
            return null;
        }

        return $user;
    }
}
