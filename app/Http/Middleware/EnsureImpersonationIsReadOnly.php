<?php

namespace App\Http\Middleware;

use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the read-only boundary advertised in the impersonation banner.
 *
 * While a superadmin is impersonating another account, every mutating request
 * is refused with 403 — except stopping impersonation, logging out, and
 * switching the viewing language (which stays in the session). Fortify's
 * password-confirmation and two-factor routes are refused regardless of HTTP
 * method so a superadmin can never read a target's TOTP secrets or bounce
 * step-up confirmation across identities.
 */
class EnsureImpersonationIsReadOnly
{
    /** @var list<string> */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** @var list<string> */
    private const BLOCKED_ROUTES = [
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        'verification.verify',
    ];

    /** @var list<string> */
    private const BLOCKED_PATHS = [
        'user/confirm-password',
        'user/confirmed-password-status',
        'user/two-factor-*',
        'user/confirmed-two-factor-authentication',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! Impersonation::isActive($request)) {
            return $next($request);
        }

        if ($this->isBlockedRoute($request)) {
            abort(403, __('impersonation.read_only'));
        }

        if (in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return $next($request);
        }

        if ($this->isAllowedEscapeRoute($request)) {
            return $next($request);
        }

        abort(403, __('impersonation.read_only'));
    }

    private function isBlockedRoute(Request $request): bool
    {
        return $request->routeIs(...self::BLOCKED_ROUTES)
            || $request->is(...self::BLOCKED_PATHS);
    }

    private function isAllowedEscapeRoute(Request $request): bool
    {
        return ($request->isMethod('DELETE') && $request->routeIs('impersonate.stop'))
            || ($request->isMethod('POST') && $request->routeIs('logout'))
            || ($request->isMethod('POST') && $request->routeIs('locale.update'));
    }
}
