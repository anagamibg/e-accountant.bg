<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Services\DependencyReport;
use App\Services\SystemReport;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The state of the installation, for the one person who can act on it.
 *
 * The update check is a separate action rather than part of the page: it
 * makes some sixty requests to two package registries, which is not something
 * to do every time somebody opens a screen.
 */
class SystemController extends Controller
{
    public function index(SystemReport $report, DependencyReport $dependencies): Response
    {
        $cached = $dependencies->cached();

        return Inertia::render('superadmin/system', [
            'system' => $report->all(),
            'dependencies' => $cached,
            // Handed over as a briefing to copy rather than a table to read
            // back out by hand: retyping sixty package names is the step
            // where an upgrade quietly skips one.
            'updatePrompt' => $cached === null ? null : $dependencies->prompt($cached),
        ]);
    }

    public function updates(Request $request, DependencyReport $dependencies): RedirectResponse
    {
        $dependencies->get(refresh: true);

        activity()
            ->causedBy($request->user())
            ->event('system.update_check')
            ->log('Checked for package updates');

        return Referrer::back($request, route('superadmin.system.index'))
            ->with('success', __('system.updates_checked'));
    }
}
