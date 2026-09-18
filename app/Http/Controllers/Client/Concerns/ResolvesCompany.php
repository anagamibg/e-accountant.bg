<?php

namespace App\Http\Controllers\Client\Concerns;

use App\Models\Company;
use App\Support\CompanyReadAudit;
use App\Support\Period;
use App\Support\PeriodResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Shared plumbing for the client dashboards.
 */
trait ResolvesCompany
{
    protected function authorizeCompany(Company $company): void
    {
        $this->authorize('viewDashboard', $company);

        CompanyReadAudit::record(request(), $company);
    }

    protected function period(Request $request, Company $company): Period
    {
        return app(PeriodResolver::class)->resolve($request, $company);
    }

    /**
     * Props every company screen needs: which company and which period.
     *
     * The screens are mounted in all three areas, so they never state who is
     * reading them — the URL does that, and the sidebar and the banner read
     * it off the URL.
     *
     * @return array<string, mixed>
     */
    protected function baseProps(Company $company, Period $period): array
    {
        return [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'eik' => $company->eik,
                'vat_number' => $company->vat_number,
                'city' => $company->city,
                'address' => $company->address,
                'mol' => $company->mol,
                'is_active' => $company->is_active,
                // The menu is built from the company on the page, so the
                // company has to say what this reader may do with it.
                // Offering an action that answers 403 is worse than not
                // offering it.
                'can_upload' => Gate::allows('upload', $company),
            ],
            'period' => $period->toArray(),
        ];
    }
}
