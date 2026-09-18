<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Client\Concerns\ResolvesCompany;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DashboardLayout;
use App\Services\DashboardMetrics;
use App\Support\DashboardModules;
use App\Support\Period;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The client's landing screen: headline figures and trend charts for one
 * company and one period.
 */
class OverviewController extends Controller
{
    use ResolvesCompany;

    public function __construct(private readonly DashboardMetrics $metrics) {}

    /** Sends the user to their only company, or to the company picker. */
    public function index(Request $request): RedirectResponse|Response
    {
        $companies = Company::query()
            ->visibleTo($request->user())
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'eik', 'city']);

        if ($companies->count() === 1) {
            return redirect()->route('client.overview', $companies->first());
        }

        return Inertia::render('client/companies', [
            'companies' => $companies,
        ]);
    }

    public function show(Request $request, Company $company): Response
    {
        $this->authorizeCompany($company);

        $period = $this->period($request, $company);
        $user = $request->user();

        // Only the customer arranges their own overview. Staff looking at the
        // dashboards are looking at somebody else's figures, and an
        // impersonated session is somebody else's account, so both get the
        // default arrangement and no way to save over it.
        $customisable = $user->isClient() && ! $request->session()->has('impersonator_id');

        $saved = $customisable
            ? DashboardLayout::query()
                ->where('user_id', $user->getKey())
                ->where('company_id', $company->getKey())
                ->first()
            : null;

        $layout = $customisable
            ? DashboardModules::normalise($saved?->modules)
            : DashboardModules::defaults();

        return Inertia::render('client/overview', [
            ...$this->baseProps($company, $period),
            'context' => $this->metrics->context($company, $period),
            'layout' => [
                'modules' => $layout,
                'can_customise' => $customisable,
                'is_custom' => $saved !== null,
                // Only the customer has an arrangement to save, and only
                // the client area can save one, so staff are handed no
                // address for it rather than a dead one.
                'save_url' => $customisable ? route('client.dashboard.update', $company) : null,
                'reset_url' => $customisable ? route('client.dashboard.destroy', $company) : null,
            ],
            // A block that is switched off is not computed at all, unless the
            // customer is actively arranging their own overview.
            ...$this->figures(
                $company,
                $period,
                $layout,
                $customisable && $request->header('X-Customising') === '1',
            ),
        ]);
    }

    /**
     * The figures the visible blocks need, and nothing else.
     *
     * @param  array<int, array{key: string, width: string, visible: bool}>  $layout
     * @return array<string, mixed>
     */
    private function figures(Company $company, Period $period, array $layout, bool $customising): array
    {
        $figures = [];

        foreach (DashboardModules::sourcesFor($layout, $customising) as $source) {
            $figures[$source] = match ($source) {
                'summary' => $this->metrics->summary($company, $period),
                'monthly' => $this->metrics->monthlyFlows($company, $period),
                'monthComparison' => $this->metrics->monthComparison($company, $period),
                'cashFlow' => $this->metrics->monthlyCashFlow($company, $period),
                'expenseElements' => $this->metrics->expenseElements($company, $period),
                'revenueElements' => $this->metrics->revenueElements($company, $period),
                'expenseBreakdown' => $this->metrics->expenseBreakdown($company, $period),
                'revenueByCustomer' => $this->metrics->revenueByCustomer($company, $period),
                'topSuppliers' => $this->metrics->topSuppliers($company, $period),
                default => null,
            };
        }

        return $figures;
    }
}
