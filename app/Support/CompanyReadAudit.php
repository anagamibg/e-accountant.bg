<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Http\Request;

/**
 * Records who opened a company's records, once per (user, impersonator, company)
 * tuple per session.
 *
 * Keying on the effective identity rather than company_id alone keeps direct
 * superadmin views and impersonated views separate in the audit trail, even
 * when Auth::login() preserves session attributes across impersonation switches.
 */
final class CompanyReadAudit
{
    public const SESSION_KEY = 'companies_read';

    private const MAX_SESSION_ENTRIES = 500;

    public static function record(Request $request, Company $company): void
    {
        $user = $request->user();

        if ($user === null) {
            return;
        }

        if ($request->hasSession()) {
            $impersonatorId = Impersonation::impersonatorId($request);
            $key = sprintf('%d:%s:%d', $user->getKey(), $impersonatorId ?? 'direct', $company->getKey());

            $stored = $request->session()->get(self::SESSION_KEY, []);
            $read = is_array($stored) ? $stored : [];

            if (in_array($key, $read, true)) {
                return;
            }

            $read[] = $key;

            if (count($read) > self::MAX_SESSION_ENTRIES) {
                $read = array_slice($read, -self::MAX_SESSION_ENTRIES);
            }

            $request->session()->put(self::SESSION_KEY, $read);
        }

        activity()
            ->causedBy($user)
            ->performedOn($company)
            ->event('company.viewed')
            // An impersonated session is the superadmin reading through
            // somebody else's eyes, and the trail should not suggest the
            // customer was the one looking.
            ->withProperties(Impersonation::auditProperties($request, ['impersonating' => false]))
            ->log('Opened the company');
    }

    public static function forget(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget(self::SESSION_KEY);
    }
}
