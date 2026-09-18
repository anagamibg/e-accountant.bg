<?php

namespace App\Services;

use App\Enums\ReportType;
use App\Models\Company;
use App\Models\TrialBalanceLine;
use App\Support\AccountAmount;
use App\Support\AccountGroups;
use App\Support\CompanyCache;
use App\Support\LabelledAmount;
use App\Support\Period;
use App\Support\Turnovers;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Computes the figures shown on the client dashboards.
 *
 * Two sources, in order of preference. A trial balance the accountant
 * published for the period is used first, because it is the figure they
 * signed off on and because some customers have nothing else — a print-out of
 * the trial balance is all their software gives them. Otherwise the figures
 * are aggregated in SQL from the ledger, which carries a date on every row
 * and so answers any date range. {@see Turnovers} for why the two sources are
 * added up differently.
 *
 * Results are cached under the company's data version, so a new upload
 * invalidates them without any explicit cache clearing.
 */
class DashboardMetrics
{
    public function __construct(private readonly ActiveDataQuery $data) {}

    /**
     * Headline numbers for a period, with the change against the previous one.
     *
     * @return array<string, mixed>
     */
    public function summary(Company $company, Period $period): array
    {
        return $this->remember($company, $period, 'summary:'.$period->key(), function () use ($company, $period): array {
            $turnovers = $this->turnovers($company, $period);
            $current = $this->flowsOf($turnovers);

            // Figures that span more than the period on screen have no
            // like-for-like predecessor: January-to-June against May alone
            // would be a percentage of nothing in particular. Nor do figures
            // in another currency — January 2026 in euro against December
            // 2025 in leva reads as revenue halving overnight.
            $before = $period->previous();
            $previous = $turnovers->covers === null && $this->currencyOf($company, $period) === $this->currencyOf($company, $before)
                ? $this->flows($company, $before)
                : null;

            $balances = $this->balances($company, $period);

            return [
                'revenue' => $this->metric($current['revenue'], $previous['revenue'] ?? null),
                'expenses' => $this->metric($current['expenses'], $previous['expenses'] ?? null),
                'profit' => $this->metric($current['profit'], $previous['profit'] ?? null),
                'payroll' => $this->metric($current['payroll'], $previous['payroll'] ?? null),
                'cash' => ['value' => $balances['cash'], 'previous' => null, 'change' => null],
                'receivables' => ['value' => $balances['receivables'], 'previous' => null, 'change' => null],
                'payables' => ['value' => $balances['payables'], 'previous' => null, 'change' => null],
                'vat' => ['value' => $balances['vat'], 'previous' => null, 'change' => null],
                'taxes' => ['value' => $balances['taxes'], 'previous' => null, 'change' => null],
            ];
        });
    }

    /**
     * Revenue, expenses and profit for a period.
     *
     * @return array<string, float>
     */
    public function flows(Company $company, Period $period): array
    {
        return $this->flowsOf($this->turnovers($company, $period));
    }

    /**
     * The dates the revenue and expense figures for a period actually span,
     * when that is more than the period itself; null when they are exact.
     *
     * @return array{from: string, to: string}|null
     */
    public function flowsPeriod(Company $company, Period $period): ?array
    {
        return $this->remember($company, $period, 'covers:'.$period->key(), function () use ($company, $period): ?array {
            $covers = $this->turnovers($company, $period)->covers;

            return $covers === null
                ? null
                : ['from' => $covers->from->toDateString(), 'to' => $covers->to->toDateString()];
        });
    }

    /**
     * @return array<string, float>
     */
    private function flowsOf(Turnovers $rows): array
    {
        $revenue = $rows->ofGroup('revenue');
        $operating = $rows->ofGroup('expenses');
        $financial = $rows->ofGroup('financial_expenses');
        $payroll = $rows->ofPrefixes(['604', '605'], 'D');

        // The expenses figure shown to the client covers everything that
        // reduces the result, so revenue minus expenses equals the result
        // exactly as printed on the cards.
        $expenses = round($operating + $financial, 2);

        return [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'operating_expenses' => $operating,
            'financial_expenses' => $financial,
            'payroll' => $payroll,
            'profit' => round($revenue - $expenses, 2),
        ];
    }

    /**
     * Revenue and expenses per calendar month for the trend charts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function monthlyFlows(Company $company, Period $period): array
    {
        return $this->remember($company, $period, 'monthly:'.$period->key(), function () use ($company, $period): array {
            $ledger = $this->monthlyLedgerFlows($company, $period);
            $months = [];
            $running = 0.0;

            foreach ($period->months() as $month) {
                // A month the accountant has signed off on a trial balance
                // for is read from that; the ledger fills in the rest.
                $snapshot = $this->monthlySnapshotFlows($company, $month);
                $figures = $snapshot ?? $ledger[$month] ?? ['revenue' => 0.0, 'expenses' => 0.0];

                $profit = round($figures['revenue'] - $figures['expenses'], 2);
                $running = round($running + $profit, 2);

                $months[] = [
                    'month' => $month,
                    'revenue' => round($figures['revenue'], 2),
                    'expenses' => round($figures['expenses'], 2),
                    'profit' => $profit,
                    'cumulative_profit' => $running,
                    'source' => match (true) {
                        $snapshot !== null => 'trial_balance',
                        isset($ledger[$month]) => 'ledger',
                        default => null,
                    },
                ];
            }

            return $months;
        });
    }

    /**
     * Every month of a year side by side, for comparing them.
     *
     * The table always covers the whole calendar year rather than the period
     * on screen: picking a single month would otherwise leave a comparison
     * with one row in it. Months nothing has been uploaded for are marked, so
     * an empty month is not read as a month with no business in it.
     *
     * @return array<string, mixed>
     */
    public function monthComparison(Company $company, Period $period): array
    {
        $year = (int) $period->to->year;

        return $this->remember($company, $period, "comparison:{$year}:".$period->key(), function () use ($company, $period, $year): array {
            $months = collect($this->monthlyFlows($company, Period::year($year)))->keyBy('month');
            $coverage = $this->data->coverage($company);
            $selected = $period->months();

            $rows = [];
            $totals = ['revenue' => 0.0, 'expenses' => 0.0, 'profit' => 0.0];

            foreach (Period::year($year)->months() as $month) {
                /** @var array<string, mixed>|null $figures */
                $figures = $months->get($month);

                /** @var array<string, bool> $covered */
                $covered = $coverage->get($month, []);

                $row = [
                    'month' => $month,
                    'revenue' => (float) ($figures['revenue'] ?? 0.0),
                    'expenses' => (float) ($figures['expenses'] ?? 0.0),
                    'profit' => (float) ($figures['profit'] ?? 0.0),
                    'cumulative_profit' => (float) ($figures['cumulative_profit'] ?? 0.0),
                    // A month with an upload is still a month without figures
                    // when the upload is a cumulative report nothing earlier
                    // can be subtracted from. A zero there would read as a
                    // month with no business in it.
                    'has_data' => $covered !== []
                        && (($figures['source'] ?? null) !== null || isset($covered['ledger'])),
                    'in_period' => in_array($month, $selected, true),
                ];

                foreach (['revenue', 'expenses', 'profit'] as $column) {
                    $totals[$column] = round($totals[$column] + $row[$column], 2);
                }

                $rows[] = $row;
            }

            return ['year' => $year, 'months' => $rows, 'totals' => $totals];
        });
    }

    /**
     * Revenue and expenses per month from the ledger, in one query.
     *
     * @return array<string, array{revenue: float, expenses: float}>
     */
    private function monthlyLedgerFlows(Company $company, Period $period): array
    {
        $rows = $this->data->ledgerForPeriod($company, $period)
            ->toBase()
            ->selectRaw("DATE_FORMAT(entry_date, '%Y-%m') as month")
            ->selectRaw('account_code')
            ->selectRaw('SUM(debit) as debit')
            ->selectRaw('SUM(credit) as credit')
            ->groupBy('month', 'account_code')
            ->get();

        $months = [];

        foreach ($rows as $row) {
            $month = (string) $row->month;
            $months[$month] ??= ['revenue' => 0.0, 'expenses' => 0.0];

            $code = (string) $row->account_code;
            $debit = (float) $row->debit;
            $credit = (float) $row->credit;

            if (AccountGroups::inGroup($code, 'revenue')) {
                $months[$month]['revenue'] += $credit - $debit;
            }

            if (AccountGroups::inGroup($code, 'expenses') || AccountGroups::inGroup($code, 'financial_expenses')) {
                $months[$month]['expenses'] += $debit - $credit;
            }
        }

        return $months;
    }

    /**
     * Revenue and expenses for one month from trial balances, or null when
     * none covers it.
     *
     * @return array{revenue: float, expenses: float}|null
     */
    private function monthlySnapshotFlows(Company $company, string $month): ?array
    {
        [$year, $number] = array_map('intval', explode('-', $month));
        $turnovers = $this->data->snapshotTurnovers($company, Period::month($year, $number));

        if ($turnovers === null) {
            return null;
        }

        $rows = Turnovers::fromSnapshot($turnovers);

        return [
            'revenue' => $rows->ofGroup('revenue'),
            'expenses' => round($rows->ofGroup('expenses') + $rows->ofGroup('financial_expenses'), 2),
        ];
    }

    /**
     * Turnovers for a period, from the report the accountant published.
     *
     * A trial balance is preferred for the same reason balances are: it is
     * the figure they signed off on. The ledger is used when no snapshot
     * covers the period and none can be differenced out of two cumulative
     * ones.
     */
    private function turnovers(Company $company, Period $period): Turnovers
    {
        $snapshot = $this->data->snapshotTurnovers($company, $period);

        if ($snapshot !== null) {
            return Turnovers::fromSnapshot($snapshot);
        }

        $ledger = $this->ledgerTurnovers($company, $period);

        if ($ledger->isNotEmpty()) {
            return Turnovers::fromLedger($ledger);
        }

        // Nothing narrower exists: the one cumulative report there is, with
        // its own dates attached so the screen can say what it is showing.
        // Without this a company whose accountant uploads a single January-
        // to-June report read zero revenue for every month, quarter and year.
        $enclosing = $this->data->enclosingSnapshotTurnovers($company, $period);

        return $enclosing === null
            ? Turnovers::fromLedger($ledger)
            : Turnovers::fromSnapshot($enclosing['rows'], $enclosing['period']);
    }

    /**
     * Cash movements per month, from the cash and bank accounts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function monthlyCashFlow(Company $company, Period $period): array
    {
        return $this->remember($company, $period, 'cashflow:'.$period->key(), function () use ($company, $period): array {
            $query = $this->data->ledgerForPeriod($company, $period, excludeClosing: false)
                ->toBase()
                ->selectRaw("DATE_FORMAT(entry_date, '%Y-%m') as month")
                ->selectRaw('SUM(debit) as inflow')
                ->selectRaw('SUM(credit) as outflow')
                ->groupBy('month');

            $this->whereGroup($query, 'cash');

            $rows = $query->get()->keyBy('month');
            $result = [];

            foreach ($period->months() as $month) {
                $row = $rows->get($month);
                $inflow = round((float) ($row->inflow ?? 0), 2);
                $outflow = round((float) ($row->outflow ?? 0), 2);

                // A trial balance states the turnover of the cash accounts,
                // which is money in and money out for the month it covers.
                if ($inflow === 0.0 && $outflow === 0.0) {
                    [$inflow, $outflow] = $this->snapshotCashFlow($company, $month) ?? [0.0, 0.0];
                }

                $result[] = [
                    'month' => $month,
                    'inflow' => $inflow,
                    'outflow' => $outflow,
                    'net' => round($inflow - $outflow, 2),
                ];
            }

            return $result;
        });
    }

    /**
     * Money in and out of the cash accounts for one month, from a snapshot.
     *
     * @return array{float, float}|null
     */
    private function snapshotCashFlow(Company $company, string $month): ?array
    {
        [$year, $number] = array_map('intval', explode('-', $month));
        $turnovers = $this->data->snapshotTurnovers($company, Period::month($year, $number));

        if ($turnovers === null) {
            return null;
        }

        $rows = Turnovers::fromSnapshot($turnovers);

        return [$rows->ofPrefixes(AccountGroups::prefixes('cash'), 'D'), $rows->ofPrefixes(AccountGroups::prefixes('cash'), 'C')];
    }

    /**
     * Expense structure by analytic value, for the breakdown chart.
     *
     * @return array<int, array<string, mixed>>
     */
    public function expenseBreakdown(Company $company, Period $period, int $limit = 10): array
    {
        return $this->remember($company, $period, "expenses:{$limit}:".$period->key(), function () use ($company, $period, $limit): array {
            $query = $this->data->ledgerForPeriod($company, $period)
                ->toBase()
                ->selectRaw('account_code')
                ->selectRaw('COALESCE(leading_analytic, account_code) as label')
                ->selectRaw('SUM(debit) - SUM(credit) as amount')
                ->groupBy('account_code', 'label')
                ->havingRaw('SUM(debit) - SUM(credit) <> 0');

            $this->whereGroups($query, ['expenses', 'financial_expenses']);

            $rows = $this->topRows($query->get(), $limit);

            // Without a ledger the trial balance is the breakdown: one line
            // per expense account, under the name the company gave it.
            return $rows === [] ? $this->snapshotExpenses($company, $period, $limit) : $rows;
        });
    }

    /**
     * The expense accounts of a trial balance, as breakdown slices.
     *
     * @return array<int, array<string, mixed>>
     */
    private function snapshotExpenses(Company $company, Period $period, int $limit): array
    {
        // The same fallback as the cards, so the slices add up to them.
        $turnovers = $this->data->snapshotTurnovers($company, $period)
            ?? $this->data->enclosingSnapshotTurnovers($company, $period)['rows'] ?? null;

        if ($turnovers === null) {
            return [];
        }

        $prefixes = array_merge(
            AccountGroups::prefixes('expenses'),
            AccountGroups::prefixes('financial_expenses'),
        );

        $slices = $turnovers
            ->filter(fn (array $amounts, string $code): bool => AccountGroups::matches($code, $prefixes))
            ->map(fn (array $amounts, string $code): LabelledAmount => new LabelledAmount(
                // An account with no name of its own falls back to the
                // national chart, which is what label() does with a code.
                $this->label($amounts['name'] ?? $code, $code),
                $code,
                round($amounts['debit'], 2),
            ))
            ->values();

        return $this->rank($slices, $limit);
    }

    /**
     * Expenses split by economic element: what the money went on.
     *
     * This is a different question from the expense structure above, and the
     * one a reader without an accountant beside them usually means. A month
     * can look as if it earned nothing while the expense that took it is the
     * owner's own salary, or a depreciation charge no document ever passed
     * through their hands; neither is legible as a list of analytic values.
     *
     * The elements add up to the expenses card, so the two agree: operating
     * and financial expenses, on the debit side.
     *
     * @return array<int, array<string, mixed>>
     */
    public function expenseElements(Company $company, Period $period, int $limit = 10): array
    {
        return $this->remember($company, $period, "expense_elements:{$limit}:".$period->key(), fn (): array => $this->elements(
            $company,
            $period,
            array_merge(
                AccountGroups::prefixes('expenses'),
                AccountGroups::prefixes('financial_expenses'),
            ),
            'D',
            $limit,
        ));
    }

    /**
     * Revenue split by what was sold: production, goods, services.
     *
     * Group 70 only, for the same reason the expenses are 60 and 62: these
     * are the figures behind the cards, and a chart that counted something
     * the card does not would send the reader looking for the difference.
     *
     * @return array<int, array<string, mixed>>
     */
    public function revenueElements(Company $company, Period $period, int $limit = 10): array
    {
        return $this->remember($company, $period, "revenue_elements:{$limit}:".$period->key(), fn (): array => $this->elements(
            $company,
            $period,
            AccountGroups::prefixes('revenue'),
            'C',
            $limit,
        ));
    }

    /**
     * Turnovers of a set of groups, as one slice per economic element.
     *
     * @param  array<int, string>  $prefixes
     * @return array<int, array<string, mixed>>
     */
    private function elements(Company $company, Period $period, array $prefixes, string $side, int $limit): array
    {
        $slices = collect($this->turnovers($company, $period)->byElement($prefixes, $side))
            ->map(fn (float $amount, string $element): LabelledAmount => new LabelledAmount(
                AccountGroups::elementName($element),
                $element,
                $amount,
            ))
            ->values();

        return $this->rank($slices, $limit);
    }

    /**
     * Revenue by customer, read from the analytic values on revenue postings.
     *
     * @return array<int, array<string, mixed>>
     */
    public function revenueByCustomer(Company $company, Period $period, int $limit = 10): array
    {
        return $this->remember($company, $period, "customers:{$limit}:".$period->key(), function () use ($company, $period, $limit): array {
            $query = $this->data->ledgerForPeriod($company, $period)
                ->toBase()
                ->selectRaw('account_code')
                ->selectRaw('COALESCE(contra_analytic, account_code) as label')
                ->selectRaw('SUM(credit) - SUM(debit) as amount')
                ->groupBy('account_code', 'label')
                ->havingRaw('SUM(credit) - SUM(debit) <> 0');

            $this->whereGroup($query, 'revenue');

            return $this->topRows($query->get(), $limit);
        });
    }

    /**
     * Largest suppliers by what they invoiced during the period.
     *
     * Payments are deliberately ignored: a supplier invoiced and paid in the
     * same month would otherwise net to zero and disappear from the chart.
     *
     * @return array<int, array<string, mixed>>
     */
    public function topSuppliers(Company $company, Period $period, int $limit = 10): array
    {
        return $this->remember($company, $period, "suppliers:{$limit}:".$period->key(), function () use ($company, $period, $limit): array {
            $query = $this->data->ledgerForPeriod($company, $period)
                ->toBase()
                ->selectRaw('account_code')
                ->selectRaw('COALESCE(leading_analytic, account_code) as label')
                ->selectRaw('SUM(credit) as amount')
                ->groupBy('account_code', 'label')
                ->havingRaw('SUM(credit) <> 0');

            $this->whereGroup($query, 'payables');

            return $this->topRows($query->get(), $limit);
        });
    }

    /**
     * Closing balances of the balance sheet groups for a reporting month.
     *
     * Balances come from the trial balance snapshot when one covers the month,
     * because that is the figure the accountant signed off on. Otherwise they
     * are accumulated from the ledger up to the end of the period.
     *
     * @return array<string, float>
     */
    public function balances(Company $company, Period $period): array
    {
        return $this->remember($company, $period, 'balances:'.$period->key(), function () use ($company, $period): array {
            $snapshot = $this->data->snapshot(
                $company,
                ReportType::TrialBalance,
                (int) $period->to->year,
                (int) $period->to->month,
            );

            // The accountant's own closing balances are preferred, and when
            // none covers the month the latest earlier ones stand — which is
            // what the banner above the cards says. Accumulating the ledger
            // instead added every posting since the first upload with no
            // opening balances under it, and across the changeover it added
            // leva to euro: a year view of a company with a 2025 ledger read
            // a negative bank balance.
            $rows = $snapshot !== null
                ? $snapshot->trialBalanceLines()
                    ->get(['account_code', 'closing_debit', 'closing_credit'])
                    ->map(fn (TrialBalanceLine $line): AccountAmount => new AccountAmount(
                        $line->account_code,
                        (float) $line->closing_debit,
                        (float) $line->closing_credit,
                    ))
                : $this->data->ledger($company)
                    ->toBase()
                    ->where('entry_date', '<=', $period->to->toDateString())
                    ->selectRaw('account_code')
                    ->selectRaw('SUM(debit) as debit')
                    ->selectRaw('SUM(credit) as credit')
                    ->groupBy('account_code')
                    ->get()
                    ->map(fn (stdClass $row): AccountAmount => AccountAmount::fromRow($row));

            $vat = config('accounting.vat_accounts');

            return [
                'cash' => $this->balanceOf($rows, 'cash'),
                'receivables' => $this->balanceOf($rows, 'receivables'),
                'payables' => $this->balanceOf($rows, 'payables'),
                'taxes' => $this->balanceOf($rows, 'taxes'),
                // Positive means VAT is recoverable, negative means payable.
                // Input VAT and the refund account sit on the debit side;
                // output VAT and the payable account on the credit side.
                'vat' => round(
                    $this->balanceOfPrefixes($rows, [$vat['input'], $vat['refundable']], 'D')
                    - $this->balanceOfPrefixes($rows, [$vat['output'], $vat['payable']], 'C'),
                    2,
                ),
                'equity' => $this->balanceOf($rows, 'equity'),
            ];
        });
    }

    /** The currency of the report a period's figures are read from. */
    private function currencyOf(Company $company, Period $period): ?string
    {
        return $this->data->snapshot(
            $company,
            ReportType::TrialBalance,
            (int) $period->to->year,
            (int) $period->to->month,
        )?->currency;
    }

    /**
     * Whether the dashboard has any data at all, and what it is based on.
     *
     * @return array<string, mixed>
     */
    public function context(Company $company, Period $period): array
    {
        $snapshot = $this->data->snapshot(
            $company,
            ReportType::TrialBalance,
            (int) $period->to->year,
            (int) $period->to->month,
        );

        return [
            'snapshot_date' => $snapshot?->period_to?->toDateString(),
            'snapshot_exact' => $this->data->snapshotIsExact($snapshot, (int) $period->to->year, (int) $period->to->month),
            'flows_period' => $this->flowsPeriod($company, $period),
            'last_import_at' => $this->data->lastImportedAt($company)?->toIso8601String(),
            'currency' => $snapshot === null
                ? config('accounting.display_currency')
                : $snapshot->currency,
            'coverage' => $this->data->coverage($company),
        ];
    }

    /**
     * Ledger turnovers per account for a period.
     *
     * @return Collection<int, AccountAmount>
     */
    private function ledgerTurnovers(Company $company, Period $period): Collection
    {
        return $this->data->ledgerForPeriod($company, $period)
            ->toBase()
            ->selectRaw('account_code')
            ->selectRaw('SUM(debit) as debit')
            ->selectRaw('SUM(credit) as credit')
            ->groupBy('account_code')
            ->get()
            ->map(fn (stdClass $row): AccountAmount => AccountAmount::fromRow($row));
    }

    /**
     * @param  Collection<int, AccountAmount>  $rows
     * @param  array<int, string>  $prefixes
     */
    private function sumPrefixes(Collection $rows, array $prefixes, string $side): float
    {
        $total = 0.0;

        foreach ($rows as $row) {
            if (AccountGroups::matches($row->code, $prefixes)) {
                $total += $row->on($side);
            }
        }

        return round($total, 2);
    }

    /**
     * @param  Collection<int, AccountAmount>  $rows
     */
    private function balanceOf(Collection $rows, string $group): float
    {
        return $this->sumPrefixes(
            $rows,
            AccountGroups::prefixes($group),
            AccountGroups::naturalSide($group),
        );
    }

    /**
     * @param  Collection<int, AccountAmount>  $rows
     * @param  array<int, string>  $prefixes
     */
    private function balanceOfPrefixes(Collection $rows, array $prefixes, string $side): float
    {
        return $this->sumPrefixes($rows, $prefixes, $side);
    }

    /**
     * Turns a grouped query into chart slices, folding the long tail into a
     * single "other" slice so a pie chart stays readable.
     *
     * @param  Collection<int, stdClass>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function topRows(Collection $rows, int $limit): array
    {
        return $this->rank(
            $rows->map(fn (stdClass $row): LabelledAmount => new LabelledAmount(
                $this->label((string) $row->label, (string) $row->account_code),
                (string) $row->account_code,
                round((float) $row->amount, 2),
            )),
            $limit,
        );
    }

    /**
     * Breakdown slices, largest first, with the tail rolled into "other".
     *
     * @param  Collection<int, LabelledAmount>  $slices
     * @return array<int, array<string, mixed>>
     */
    private function rank(Collection $slices, int $limit): array
    {
        $mapped = $slices
            ->filter(fn (LabelledAmount $slice): bool => abs($slice->amount) >= 0.005)
            ->sortByDesc(fn (LabelledAmount $slice): float => abs($slice->amount))
            ->values();

        if ($mapped->count() <= $limit) {
            return $mapped->map(fn (LabelledAmount $slice): array => $slice->toArray())->all();
        }

        $rest = $mapped->slice($limit);

        return $mapped
            ->take($limit)
            ->push(new LabelledAmount(
                (string) __('dashboard.other'),
                null,
                round((float) $rest->sum(fn (LabelledAmount $slice): float => $slice->amount), 2),
            ))
            ->map(fn (LabelledAmount $slice): array => $slice->toArray())
            ->all();
    }

    /** Shortens an analytic path to its most specific level for chart labels. */
    private function label(string $raw, string $accountCode): string
    {
        if (! str_contains($raw, ':')) {
            return $raw === $accountCode
                ? trim($accountCode.' '.(AccountGroups::fallbackName($accountCode) ?? ''))
                : $raw;
        }

        $parts = array_values(array_filter(array_map('trim', explode(':', $raw))));

        return $parts === [] ? $raw : $parts[count($parts) - 1];
    }

    private function whereGroup(QueryBuilder $query, string $group): void
    {
        $this->whereGroups($query, [$group]);
    }

    /**
     * @param  array<int, string>  $groups
     */
    private function whereGroups(QueryBuilder $query, array $groups): void
    {
        $prefixes = [];

        foreach ($groups as $group) {
            $prefixes = array_merge($prefixes, AccountGroups::prefixes($group));
        }

        $query->where(function (QueryBuilder $inner) use ($prefixes): void {
            foreach ($prefixes as $prefix) {
                $inner->orWhere('account_code', 'like', $prefix.'%');
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function metric(float $current, ?float $previous): array
    {
        $change = null;

        if ($previous !== null && abs($previous) >= 0.005) {
            $change = round((($current - $previous) / abs($previous)) * 100, 1);
        }

        return [
            'value' => round($current, 2),
            'previous' => $previous === null ? null : round($previous, 2),
            'change' => $change,
        ];
    }

    /**
     * Caches a computed figure under the company's data version, so a new
     * upload silently invalidates everything derived from the old data.
     *
     * Only standard picker periods (month, quarter, ytd, year) within allowed
     * calendar bounds are persisted to the cache store. Arbitrary custom date
     * ranges bypass the cache so rotating query parameters cannot create
     * unbounded files in FileStore or exhaust inodes.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    private function remember(Company $company, Period $period, string $key, Closure $callback): mixed
    {
        if (! $period->isCacheable()) {
            return $callback();
        }

        return CompanyCache::remember($company, app()->getLocale().':'.$key, now()->addHours(6), $callback);
    }
}
