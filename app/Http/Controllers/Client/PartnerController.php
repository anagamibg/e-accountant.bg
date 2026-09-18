<?php

namespace App\Http\Controllers\Client;

use App\Enums\ReportType;
use App\Http\Controllers\Client\Concerns\ResolvesCompany;
use App\Http\Controllers\Controller;
use App\Models\AnalyticalBalanceLine;
use App\Models\Company;
use App\Models\Import;
use App\Services\ActiveDataQuery;
use App\Services\DashboardMetrics;
use App\Support\AccountGroups;
use App\Support\Period;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Customers and suppliers with their turnover and balance for the period.
 *
 * Built from the analytic trial balance when one is published, because that
 * is where the partner names live; otherwise from the ledger's analytic
 * columns.
 */
class PartnerController extends Controller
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

        $snapshot = $this->data->snapshot(
            $company,
            ReportType::AnalyticalBalance,
            (int) $period->to->year,
            (int) $period->to->month,
        );

        // Both halves of this screen come out of the same report, so it is
        // read once and split. It used to be loaded whole and filtered in PHP
        // for customers, then loaded whole and filtered again for suppliers.
        $lines = $snapshot === null
            ? collect()
            : $this->analyticLines($snapshot, ['receivables', 'payables']);

        return Inertia::render('client/partners', [
            ...$this->baseProps($company, $period),
            'context' => $this->metrics->context($company, $period),
            'customers' => $this->partners($company, $period, 'receivables', $lines),
            'suppliers' => $this->partners($company, $period, 'payables', $lines),
        ]);
    }

    /**
     * The analytic rows belonging to any of the given groups.
     *
     * The prefix filter runs in SQL so the rows of every other account never
     * leave the database — a company's analytic balance is the longest report
     * it publishes — and then AccountGroups decides, because SQL cannot know
     * that 401/1 and 4011 are the same account.
     *
     * @param  array<int, string>  $groups
     * @return Collection<int, AnalyticalBalanceLine>
     */
    private function analyticLines(Import $snapshot, array $groups): Collection
    {
        $prefixes = collect($groups)
            ->flatMap(fn (string $group): array => AccountGroups::prefixes($group))
            ->unique()
            ->all();

        return $snapshot->analyticalBalanceLines()
            ->where(function (Builder $inner) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $inner->orWhere('account_code', 'like', $prefix.'%');
                }
            })
            ->get([
                'account_code', 'analytic_name', 'analytic_path',
                'turnover_debit', 'turnover_credit', 'closing_debit', 'closing_credit',
            ]);
    }

    /**
     * @param  Collection<int, AnalyticalBalanceLine>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function partners(Company $company, Period $period, string $group, Collection $lines): array
    {
        $prefixes = AccountGroups::prefixes($group);
        $side = AccountGroups::naturalSide($group);

        if ($lines->isNotEmpty()) {
            return $lines
                ->filter(fn (AnalyticalBalanceLine $line): bool => AccountGroups::matches($line->account_code, $prefixes))
                ->map(fn (AnalyticalBalanceLine $line): array => [
                    'label' => $line->analytic_name ?? $line->analytic_path ?? $line->account_code,
                    'account_code' => $line->account_code,
                    'turnover_debit' => (float) $line->turnover_debit,
                    'turnover_credit' => (float) $line->turnover_credit,
                    'balance' => $side === 'C'
                        ? round((float) $line->closing_credit - (float) $line->closing_debit, 2)
                        : round((float) $line->closing_debit - (float) $line->closing_credit, 2),
                ])
                ->sortByDesc(fn (array $row): float => abs($row['turnover_debit']) + abs($row['turnover_credit']))
                ->values()
                ->all();
        }

        return $this->data->ledgerForPeriod($company, $period)
            ->toBase()
            ->where(function (QueryBuilder $inner) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $inner->orWhere('account_code', 'like', $prefix.'%');
                }
            })
            ->selectRaw('account_code')
            ->selectRaw('COALESCE(leading_analytic, contra_analytic, account_code) as label')
            ->selectRaw('SUM(debit) as turnover_debit')
            ->selectRaw('SUM(credit) as turnover_credit')
            ->groupBy('account_code', 'label')
            ->get()
            ->map(fn (\stdClass $row): array => [
                'label' => (string) $row->label,
                'account_code' => (string) $row->account_code,
                'turnover_debit' => round((float) $row->turnover_debit, 2),
                'turnover_credit' => round((float) $row->turnover_credit, 2),
                'balance' => $side === 'C'
                    ? round((float) $row->turnover_credit - (float) $row->turnover_debit, 2)
                    : round((float) $row->turnover_debit - (float) $row->turnover_credit, 2),
            ])
            ->sortByDesc(fn (array $row): float => abs($row['turnover_debit']) + abs($row['turnover_credit']))
            ->values()
            ->all();
    }
}
