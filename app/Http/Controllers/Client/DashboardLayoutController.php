<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Client\Concerns\ResolvesCompany;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DashboardLayout;
use App\Support\DashboardModules;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * How one customer has arranged their overview.
 *
 * The arrangement belongs to the person, not to the company: two people
 * reading the same company's figures want different things on top. Staff do
 * not arrange anything here — what they see is the default, which is also
 * what a customer gets back when they reset.
 */
class DashboardLayoutController extends Controller
{
    use ResolvesCompany;

    public function update(Request $request, Company $company): RedirectResponse
    {
        $this->authorizeCustomising($request);
        $this->authorize('viewDashboard', $company);

        $validated = $request->validate([
            'modules' => ['required', 'array', 'min:1', 'max:'.count(DashboardModules::keys())],
            'modules.*.key' => ['required', 'string', Rule::in(DashboardModules::keys())],
            'modules.*.width' => ['required', 'string', Rule::in(DashboardModules::WIDTHS)],
            'modules.*.visible' => ['required', 'boolean'],
        ]);

        DashboardLayout::query()->updateOrCreate(
            ['user_id' => $request->user()->getKey(), 'company_id' => $company->getKey()],
            // Normalising on the way in as well as on the way out keeps a
            // hand-made request from storing the same block twice.
            ['modules' => DashboardModules::normalise($validated['modules'])],
        );

        return Referrer::back($request, route('client.overview', $company))
            ->with('success', __('dashboard.layout_saved'));
    }

    public function destroy(Request $request, Company $company): RedirectResponse
    {
        $this->authorizeCustomising($request);
        $this->authorize('viewDashboard', $company);

        DashboardLayout::query()
            ->where('user_id', $request->user()->getKey())
            ->where('company_id', $company->getKey())
            ->delete();

        return Referrer::back($request, route('client.overview', $company))
            ->with('success', __('dashboard.layout_reset'));
    }

    /**
     * Saving an arrangement writes to somebody's account, so an impersonated
     * session may not do it, and staff have no arrangement of their own.
     */
    private function authorizeCustomising(Request $request): void
    {
        abort_unless(
            $request->user()->isClient() && ! $request->session()->has('impersonator_id'),
            403,
        );
    }
}
