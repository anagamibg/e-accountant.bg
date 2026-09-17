<?php

namespace App\Http\Middleware;

use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out a user whose account was deactivated during an open session, or
 * whose impersonating superadmin is no longer an active superadmin.
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            if (Impersonation::isActive($request)) {
                Impersonation::clearSessionKeys($request);
            }

            return $next($request);
        }

        // Explicit logout during impersonation must still reach our custom
        // AuthenticatedSessionController::destroy() so the impersonator's own
        // remember_token is rotated and impersonation.stopped is audited even
        // if the target was deactivated or the impersonator was demoted first.
        if (Impersonation::isActive($request) && $request->isMethod('POST') && $request->routeIs('logout')) {
            return $next($request);
        }

        if (! $user->is_active) {
            return Impersonation::terminateSession($request, __('auth.deactivated'));
        }

        // Active impersonation sessions are stored under the target's user_id
        // in the sessions table, so revoking the superadmin misses that row.
        // Re-validating the impersonator on every request enforces immediate
        // revocation on deactivation, soft-deletion, demotion or password reset.
        if (Impersonation::isActive($request) && Impersonation::resolveValidImpersonator($request) === null) {
            return Impersonation::terminateSession($request, __('auth.deactivated'));
        }

        return $next($request);
    }
}
