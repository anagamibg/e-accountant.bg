<?php

namespace App\Http\Controllers;

use App\Support\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Ends an impersonation session started by a superadmin.
 */
class ImpersonationController extends Controller
{
    public function destroy(Request $request): RedirectResponse
    {
        if (! Impersonation::isActive($request)) {
            return redirect()->route('dashboard');
        }

        $impersonator = Impersonation::resolveValidImpersonator($request);

        // The way back is only a way back while the account it leads to is
        // still allowed to be there. A superadmin demoted, deactivated,
        // soft-deleted or whose password was reset in the middle of an
        // impersonation would otherwise be signed back into an account that
        // can no longer do any of this.
        if ($impersonator === null) {
            return Impersonation::terminateSession($request);
        }

        activity()
            ->causedBy($impersonator)
            ->performedOn($request->user())
            ->event('impersonation.stopped')
            ->log('Stopped impersonating user');

        Auth::login($impersonator);

        // Cleared after Auth::login(): RecordSuccessfulLogin reads
        // impersonator_id to distinguish returning from a real sign-in, and
        // clearing auth.password_confirmed_at prevents any step-up state from
        // ever surviving the transition back.
        Impersonation::clearSessionKeys($request);
        $request->session()->regenerate();
        Inertia::clearHistory();

        return redirect()->route('superadmin.users.index')
            ->with('success', __('impersonation.stopped'));
    }
}
