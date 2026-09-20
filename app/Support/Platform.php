<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Defaults the superadmin can change, with the shipped values behind them.
 *
 * Each reading falls back the same way: what the firm chose in settings, and
 * failing that what config/accounting.php ships. A company may override the
 * accounting rule for itself; see Company::closingAccountPrefixes().
 */
final class Platform
{
    /**
     * Default portal language when neither a signed-in user's preference nor a
     * session switcher override is set.
     */
    public static function defaultLocale(): string
    {
        $supported = array_map(
            'strval',
            array_keys((array) config('app.available_locales', ['bg' => 'Български'])),
        );

        $configured = Setting::get('default_locale');

        if (is_string($configured) && in_array($configured, $supported, true)) {
            return $configured;
        }

        return (string) config('app.locale', 'bg');
    }

    /**
     * Days without an upload after which a company is flagged as behind.
     */
    public static function staleAfterDays(): int
    {
        return (int) Setting::get('stale_after_days', config('accounting.stale_after_days', 45));
    }

    /**
     * Whether staff must enrol a one-time-code app before working with data.
     *
     * Off by default: switching it on locks every accountant out of their
     * companies until they have enrolled, which is the point, but it is not
     * something a portal should decide for a firm. Clients are never asked —
     * the switch is about the accounts that can read every customer's books.
     */
    public static function requireTwoFactorForAdmins(): bool
    {
        return (bool) Setting::get('require_two_factor_for_admins', false);
    }

    /**
     * Account prefixes that year-end entries are booked to. Postings against
     * these accounts are not revenue or expense.
     *
     * @return array<int, string>
     */
    public static function closingAccountPrefixes(): array
    {
        $configured = Setting::get('closing_account_prefixes');

        if (is_array($configured) && $configured !== []) {
            return array_values(array_filter(array_map('strval', $configured)));
        }

        return config('accounting.closing_account_prefixes', ['12']);
    }
}
