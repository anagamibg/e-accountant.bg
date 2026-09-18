<?php

namespace App\Http\Controllers\Client;

use App\Enums\ReportType;
use App\Http\Controllers\Client\Concerns\ResolvesCompany;
use App\Http\Controllers\Controller;
use App\Models\AnalyticalBalanceLine;
use App\Models\Company;
use App\Models\TrialBalanceLine;
use App\Services\ActiveDataQuery;
use App\Services\DashboardMetrics;
use App\Support\AccountGroups;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The trial balance as the accountant sees it, grouped by account class and
 * expandable down to the analytic dimension.
 */
class TrialBalanceController extends Controller
{
    use ResolvesCompany;

    public function __construct(
        private readonly ActiveDataQuery $data,
        private readonly DashboardMetrics $metrics,
    ) {}

    public function index(Request $request, Company $company): Response
    {
        $this->authorizeCompany($company);

        $period = $this->period($request, $company);
        $year = (int) $period->to->year;
        $month = (int) $period->to->month;

        $snapshot = $this->data->snapshot($company, ReportType::TrialBalance, $year, $month);
        $analytical = $this->data->snapshot($company, ReportType::AnalyticalBalance, $year, $month);

        return Inertia::render('client/trial-balance', [
            ...$this->baseProps($company, $period),
            'context' => $this->metrics->context($company, $period),
            'rows' => $snapshot === null ? [] : $this->synthetic($snapshot->trialBalanceLines()->orderBy('account_code')->get()),
            'analytical' => $analytical === null ? [] : $this->analytical($analytical->analyticalBalanceLines()->orderBy('account_code')->orderBy('row_no')->get()),
            'snapshot' => $snapshot === null ? null : [
                'id' => $snapshot->id,
                'period_label' => $snapshot->periodLabel(),
                'period_to' => $snapshot->period_to?->toDateString(),
                'currency' => $snapshot->currency,
            ],
        ]);
    }

    /**
     * @param  Collection<int, TrialBalanceLine>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function synthetic(Collection $lines): array
    {
        return $lines->map(fn ($line): array => [
            'account_code' => $line->account_code,
            'account_name' => $line->account_name ?: AccountGroups::fallbackName($line->account_code),
            'class' => (int) substr($line->account_code, 0, 1),
            'opening_debit' => (float) $line->opening_debit,
            'opening_credit' => (float) $line->opening_credit,
            'turnover_debit' => (float) $line->turnover_debit,
            'turnover_credit' => (float) $line->turnover_credit,
            'closing_debit' => (float) $line->closing_debit,
            'closing_credit' => (float) $line->closing_credit,
        ])->all();
    }

    /**
     * @param  Collection<int, AnalyticalBalanceLine>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function analytical(Collection $lines): array
    {
        return $lines->map(fn ($line): array => [
            'account_code' => $line->account_code,
            'account_name' => AccountGroups::fallbackName($line->account_code),
            'analytic_path' => $line->analytic_path,
            'analytic_group' => $line->analytic_group,
            'analytic_name' => $line->analytic_name,
            'opening_debit' => (float) $line->opening_debit,
            'opening_credit' => (float) $line->opening_credit,
            'turnover_debit' => (float) $line->turnover_debit,
            'turnover_credit' => (float) $line->turnover_credit,
            'closing_debit' => (float) $line->closing_debit,
            'closing_credit' => (float) $line->closing_credit,
        ])->all();
    }
}
