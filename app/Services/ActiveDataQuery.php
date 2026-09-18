<?php

namespace App\Services;

use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Models\Company;
use App\Models\Import;
use App\Models\LedgerEntry;
use App\Models\TrialBalanceLine;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Single entry point for reading published accounting data.
 *
 * Two different shapes of data live side by side:
 *
 *  - Trial balances are snapshots. They state balances as of the end of the
 *    period printed in their header, so a snapshot is only meaningful for the
 *    month it actually covers.
 *  - The chronological ledger carries a date on every row, so any date range
 *    can be aggregated from it directly.
 *
 * Every read goes through this class so that superseded rows, unconfirmed
 * uploads and failed parses can never leak into a figure shown to a client.
 *
 * Which import a month's figures come from is asked once per request and
 * remembered: a dashboard walks the months of a year several times over —
 * once for the headline figures, once for the chart, once for the cash flow —
 * and the answer for June cannot change between those passes. An instance is
 * built for whoever injected it and thrown away with the request, so nothing
 * here outlives a publish.
 */
class ActiveDataQuery
{
    /**
     * Answers already given during this request, by question.
     *
     * @var array<string, mixed>
     */
    private array $memo = [];

    /**
     * The trial balance snapshot to use for a reporting month.
     *
     * Returns the snapshot whose period ends inside that month. When there is
     * none, the most recent earlier snapshot is returned so the UI can show a
     * clearly labelled "data as of" badge instead of an empty screen.
     */
    public function snapshot(Company $company, ReportType $type, int $year, int $month): ?Import
    {
        $key = sprintf('snapshot:%d:%s:%04d-%02d', $company->getKey(), $type->value, $year, $month);

        return $this->remember($key, function () use ($company, $type, $year, $month): ?Import {
            $monthEnd = CarbonImmutable::create($year, $month, 1)->endOfMonth()->startOfDay();
            $monthStart = CarbonImmutable::create($year, $month, 1)->startOfDay();

            $exact = $this->snapshotQuery($company, $type)
                ->whereBetween('period_to', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->orderByDesc('period_to')
                ->orderByDesc('id')
                ->first();

            if ($exact !== null) {
                return $exact;
            }

            return $this->snapshotQuery($company, $type)
                ->where('period_to', '<', $monthStart->toDateString())
                ->orderByDesc('period_to')
                ->orderByDesc('id')
                ->first();
        });
    }

    /** True when the snapshot actually covers the requested month. */
    public function snapshotIsExact(?Import $snapshot, int $year, int $month): bool
    {
        if ($snapshot?->period_to === null) {
            return false;
        }

        return (int) $snapshot->period_to->year === $year
            && (int) $snapshot->period_to->month === $month;
    }

    /**
     * Turnovers for a period taken from trial balance snapshots.
     *
     * Only usable when a snapshot covers exactly the requested period, or when
     * two year-to-date snapshots with the same start can be differenced.
     * Returns null when neither applies and the caller should use the ledger.
     *
     * The account's own name travels with its figures: a printed trial balance
     * is often the only place a company's own wording for an account appears,
     * and a breakdown labelled "602/4" instead of "СОФТ.УСЛУГИ" is no
     * breakdown at all.
     *
     * @return Collection<string, array{debit: float, credit: float, name: string|null}>|null
     */
    public function snapshotTurnovers(Company $company, Period $period): ?Collection
    {
        $key = 'turnovers:'.$company->getKey().':'.$period->key();

        // Remembered here rather than through remember(): "no snapshot covers
        // this period" is an answer worth keeping, and a nullable Collection
        // cannot travel through a callable without tripping the invariance
        // of its own value type.
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $this->computeSnapshotTurnovers($company, $period);
        }

        $turnovers = $this->memo[$key];

        // A copy, so that a caller folding these figures into its own cannot
        // reach into what the next caller will be handed.
        return $turnovers instanceof Collection ? $turnovers->collect() : null;
    }

    /**
     * Turnovers of the newest trial balance ending inside a period, together
     * with the dates it actually spans.
     *
     * The last resort, for a period that cannot be isolated: a single
     * cumulative report from 1 January to 30 June, with no May report to
     * subtract, answers neither "June" nor "the second quarter". It does
     * answer January to June, and that is better shown with its dates than
     * replaced by zeros. The caller is responsible for saying so.
     *
     * @return array{period: Period, rows: Collection<string, array{debit: float, credit: float, name: string|null}>}|null
     */
    public function enclosingSnapshotTurnovers(Company $company, Period $period): ?array
    {
        $key = 'enclosing:'.$company->getKey().':'.$period->key();

        /** @var array{period: Period, rows: Collection<string, array{debit: float, credit: float, name: string|null}>}|null $found */
        $found = $this->remember($key, function () use ($company, $period): ?array {
            // The newest end date first, and of those the widest report, so
            // a year-to-date file wins over a quarter that ends on the same day.
            $import = $this->snapshotQuery($company, ReportType::TrialBalance)
                ->whereNotNull('period_from')
                ->whereBetween('period_to', [$period->from->toDateString(), $period->to->toDateString()])
                ->orderByDesc('period_to')
                ->orderBy('period_from')
                ->orderByDesc('id')
                ->first();

            if ($import === null || $import->period_from === null || $import->period_to === null) {
                return null;
            }

            return [
                'period' => new Period(
                    CarbonImmutable::parse($import->period_from)->startOfDay(),
                    CarbonImmutable::parse($import->period_to)->startOfDay(),
                ),
                'rows' => $this->turnoversOf($import),
            ];
        });

        return $found === null ? null : ['period' => $found['period'], 'rows' => $found['rows']->collect()];
    }

    /**
     * @return Collection<string, array{debit: float, credit: float, name: string|null}>|null
     */
    private function computeSnapshotTurnovers(Company $company, Period $period): ?Collection
    {
        $exact = $this->snapshotQuery($company, ReportType::TrialBalance)
            ->where('period_from', $period->from->toDateString())
            ->where('period_to', $period->to->toDateString())
            ->orderByDesc('id')
            ->first();

        if ($exact !== null) {
            return $this->turnoversOf($exact);
        }

        $end = $this->snapshotQuery($company, ReportType::TrialBalance)
            ->where('period_to', $period->to->toDateString())
            ->orderByDesc('id')
            ->first();

        if ($end === null || $end->period_from === null) {
            return null;
        }

        // Year-to-date file: subtract the previous cumulative snapshot that
        // starts on the same day to isolate the requested period.
        $start = $this->snapshotQuery($company, ReportType::TrialBalance)
            ->where('period_from', $end->period_from->toDateString())
            ->where('period_to', $period->from->subDay()->toDateString())
            ->orderByDesc('id')
            ->first();

        if ($start === null) {
            return null;
        }

        $result = $this->turnoversOf($end);

        foreach ($this->turnoversOf($start) as $code => $amounts) {
            $current = $result->get($code, ['debit' => 0.0, 'credit' => 0.0, 'name' => $amounts['name']]);

            $result->put($code, [
                'debit' => round($current['debit'] - $amounts['debit'], 2),
                'credit' => round($current['credit'] - $amounts['credit'], 2),
                'name' => $current['name'] ?? $amounts['name'],
            ]);
        }

        return $result;
    }

    /**
     * Ledger rows that currently count towards published figures.
     *
     * @return Builder<LedgerEntry>
     */
    public function ledger(Company $company): Builder
    {
        return LedgerEntry::query()
            ->where('ledger_entries.company_id', $company->getKey())
            ->whereNull('ledger_entries.superseded_by_import_id')
            ->whereIn('ledger_entries.import_id', $this->activeImportIds($company, ReportType::Ledger));
    }

    /**
     * Ledger rows restricted to a period, excluding closing entries.
     *
     * @return Builder<LedgerEntry>
     */
    public function ledgerForPeriod(Company $company, Period $period, bool $excludeClosing = true): Builder
    {
        $query = $this->ledger($company)
            ->whereBetween('entry_date', [$period->from->toDateString(), $period->to->toDateString()]);

        if ($excludeClosing) {
            foreach ($company->closingAccountPrefixes() as $prefix) {
                $query->where(function (Builder $inner) use ($prefix): void {
                    $inner->whereNull('contra_account_code')
                        ->orWhere('contra_account_code', 'not like', $prefix.'%');
                });
            }
        }

        return $query;
    }

    /**
     * Months for which each report type has data, for the coverage grid.
     *
     * @return Collection<string, array<string, bool>> keyed by "YYYY-MM"
     */
    public function coverage(Company $company): Collection
    {
        /** @var Collection<string, array<string, bool>> $coverage */
        $coverage = $this->remember('coverage:'.$company->getKey(), function () use ($company): Collection {
            $imports = Import::query()
                ->where('company_id', $company->getKey())
                ->where('status', ImportStatus::Imported->value)
                ->get(['report_type', 'period_from', 'period_to', 'period_year', 'period_month']);

            return self::foldCoverage($imports)->sortKeys();
        });

        return $coverage->collect();
    }

    /**
     * The months a set of imports covers, keyed by "YYYY-MM".
     *
     * Static because the staff company list folds every company's imports in
     * one pass rather than asking per company; see Staff\CompanyController.
     *
     * @param  iterable<int, Import>  $imports
     * @return Collection<string, array<string, bool>>
     */
    public static function foldCoverage(iterable $imports): Collection
    {
        /** @var Collection<string, array<string, bool>> $coverage */
        $coverage = collect();

        foreach ($imports as $import) {
            if ($import->report_type === null) {
                continue;
            }

            foreach (self::monthsOf($import) as $month) {
                $entry = $coverage->get($month, []);
                $entry[$import->report_type->value] = true;
                $coverage->put($month, $entry);
            }
        }

        return $coverage;
    }

    /**
     * Calendar months an import provides data for.
     *
     * @return array<int, string>
     */
    public function monthsCoveredBy(Import $import): array
    {
        return self::monthsOf($import);
    }

    /**
     * @return array<int, string>
     */
    private static function monthsOf(Import $import): array
    {
        if ($import->period_from === null || $import->period_to === null) {
            return [sprintf('%04d-%02d', $import->period_year, $import->period_month)];
        }

        $period = new Period(
            CarbonImmutable::parse($import->period_from),
            CarbonImmutable::parse($import->period_to),
        );

        // A snapshot states balances at its end date; it does not "cover" the
        // whole cumulative range the way dated ledger rows do.
        if ($import->report_type?->isSnapshot() === true) {
            return [$period->to->format('Y-m')];
        }

        return $period->months();
    }

    /**
     * Coverage for a whole list of companies, in one query.
     *
     * The staff company list draws this grid on every card. Asking per
     * company turned the landing screen of every accountant into one query
     * per row, and the rows are the whole point of the screen.
     *
     * @param  array<int, int>  $companyIds
     * @return Collection<int, Collection<string, array<string, bool>>>
     */
    public function coverageFor(array $companyIds): Collection
    {
        if ($companyIds === []) {
            return collect();
        }

        $byCompany = Import::query()
            ->whereIn('company_id', $companyIds)
            ->where('status', ImportStatus::Imported->value)
            ->get(['company_id', 'report_type', 'period_from', 'period_to', 'period_year', 'period_month'])
            ->groupBy('company_id');

        /** @var Collection<int, Collection<string, array<string, bool>>> $coverage */
        $coverage = collect();

        foreach ($companyIds as $id) {
            $folded = self::foldCoverage($byCompany->get($id, collect()))->sortKeys();

            $this->memo['coverage:'.$id] = $folded;
            $coverage->put($id, $folded);
        }

        return $coverage;
    }

    /**
     * The last publish of each of a list of companies, in one query.
     *
     * @param  array<int, int>  $companyIds
     * @return Collection<int, CarbonImmutable>
     */
    public function lastImportedAtFor(array $companyIds): Collection
    {
        if ($companyIds === []) {
            return collect();
        }

        $latest = Import::query()
            ->whereIn('company_id', $companyIds)
            ->where('status', ImportStatus::Imported->value)
            ->groupBy('company_id')
            ->pluck(DB::raw('max(imported_at)'), 'company_id');

        /** @var Collection<int, CarbonImmutable> $result */
        $result = collect();

        foreach ($companyIds as $id) {
            $value = $latest->get($id);
            $parsed = $value === null ? null : CarbonImmutable::parse($value);

            $this->memo['last-import:'.$id] = $parsed;

            if ($parsed !== null) {
                $result->put($id, $parsed);
            }
        }

        return $result;
    }

    /** The most recent month with any published data. */
    public function latestMonth(Company $company): ?string
    {
        return $this->coverage($company)->keys()->last();
    }

    public function lastImportedAt(Company $company): ?CarbonImmutable
    {
        return $this->remember('last-import:'.$company->getKey(), function () use ($company): ?CarbonImmutable {
            $value = Import::query()
                ->where('company_id', $company->getKey())
                ->where('status', ImportStatus::Imported->value)
                ->max('imported_at');

            return $value === null ? null : CarbonImmutable::parse($value);
        });
    }

    /**
     * @return Builder<Import>
     */
    private function snapshotQuery(Company $company, ReportType $type): Builder
    {
        // Named columns rather than everything: an import row carries a
        // `summary` JSON of a few kilobytes that no caller of this reads, and
        // these queries run once per month of the year being drawn.
        return Import::query()
            ->select([
                'id', 'company_id', 'report_type', 'status',
                'period_from', 'period_to', 'period_year', 'period_month',
                'currency',
            ])
            ->where('company_id', $company->getKey())
            ->where('report_type', $type->value)
            ->where('status', ImportStatus::Imported->value);
    }

    /**
     * @return array<int, int>
     */
    private function activeImportIds(Company $company, ReportType $type): array
    {
        return $this->remember(
            'active-ids:'.$company->getKey().':'.$type->value,
            fn (): array => $this->snapshotQuery($company, $type)->pluck('id')->all(),
        );
    }

    /**
     * The answer to a question already asked during this request.
     *
     * array_key_exists rather than ??, because "no snapshot covers that
     * month" is an answer worth remembering and null is how it is spelled.
     *
     * @template TAnswer
     *
     * @param  callable(): TAnswer  $resolve
     * @return TAnswer
     */
    private function remember(string $key, callable $resolve): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $resolve();
        }

        return $this->memo[$key];
    }

    /**
     * @return Collection<string, array{debit: float, credit: float, name: string|null}>
     */
    private function turnoversOf(Import $import): Collection
    {
        return $import->trialBalanceLines()
            ->get(['account_code', 'account_name', 'turnover_debit', 'turnover_credit'])
            ->mapWithKeys(fn (TrialBalanceLine $line): array => [
                (string) $line->account_code => [
                    'debit' => (float) $line->turnover_debit,
                    'credit' => (float) $line->turnover_credit,
                    'name' => $this->accountName($line),
                ],
            ]);
    }

    /** The name the report gave an account, if it gave one. */
    private function accountName(TrialBalanceLine $line): ?string
    {
        $name = $line->account_name;

        return is_string($name) && trim($name) !== '' ? $name : null;
    }
}
