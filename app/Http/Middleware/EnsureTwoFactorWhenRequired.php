<?php

namespace App\Http\Middleware;

use App\Support\Area;
use App\Support\Impersonation;
use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second factor, when the firm has made it a condition of working here.
 *
 * An accountant reads every company assigned to them and a superadmin reads
 * all of them, so `require_two_factor_for_admins` is the firm saying those
 * accounts may not be protected by a password alone. With it on, staff who
 * have not enrolled are sent to their own security screen and kept there.
 *
 * Three accounts are deliberately let through. A customer is not who the
 * switch is about. An impersonated session is the superadmin's doing, not the
 * account's, and the person sitting there could not enrol on somebody else's
 * behalf anyway — provided the impersonator is still an active superadmin who
 * satisfies the firm's second-factor policy. And the account screens themselves
 * are mounted outside every area this guards, so enrolment — and signing out —
 * stay reachable.
 */
class EnsureTwoFactorWhenRequired
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if (Impersonation::isActive($request)) {
            $impersonator = Impersonation::resolveValidImpersonator($request);

            if ($impersonator === null) {
                return Impersonation::terminateSession($request, __('auth.deactivated'));
            }

            if (! Platform::requireTwoFactorForAdmins() || $impersonator->hasTwoFactorEnabled()) {
                return $next($request);
            }

            $security = Area::forRole($user->role)->route('security.edit');

            return $request->expectsJson()
                ? abort(403, 'Two-factor authentication is required.')
                : redirect()->to($security);
        }

        if ($user->isClient() || ! Platform::requireTwoFactorForAdmins() || $user->hasTwoFactorEnabled()) {
            return $next($request);
        }

        $security = Area::forRole($user->role)->route('security.edit');

        return $request->expectsJson()
            ? abort(403, 'Two-factor authentication is required.')
            : redirect()->to($security);
    }
}
