<?php

namespace App\Imports\Validation;

use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Models\Company;
use App\Models\Import;
use App\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Sanity checks run before an upload is published.
 *
 * The goal is that an accountant never has to open the source file again to
 * confirm the portal received what they exported.
 */
class ImportChecks
{
    /**
     * @param  array<string, mixed>  $summary
     * @return array<int, Check>
     */
    public function run(Import $import, Company $company, array $summary): array
    {
        return array_values(array_filter([
            $this->companyMatches($import, $company),
            $this->companyNameMatches($import, $company),
            $this->currencyStated($import, $summary),
            $this->balanced($import, $summary),
            $this->accountScope($import, $summary),
            $this->rowSumMatchesReportTotal($summary),
            $this->duplicateFile($import, $company),
            $this->periodMatchesReportingMonth($import),
            $this->wholeMonths($import),
            $this->ledgerAgainstTrialBalance($import, $company, $summary),
        ]));
    }

    /** The EIK in the file must be the EIK of the company being uploaded to. */
    private function companyMatches(Import $import, Company $company): Check
    {
        if ($import->detected_eik === null) {
            return Check::warning('eik', __('imports.checks.eik_missing'));
        }

        if ($import->detected_eik !== $company->eik) {
            return Check::blocking('eik', __('imports.checks.eik_mismatch', [
                'file' => $import->detected_eik,
                'company' => $company->eik,
            ]));
        }

        return Check::ok('eik', __('imports.checks.eik_ok', ['eik' => $company->eik]));
    }

    private function companyNameMatches(Import $import, Company $company): ?Check
    {
        if ($import->detected_company_name === null) {
            return null;
        }

        $normalise = static fn (string $value): string => preg_replace(
            '/[^\p{L}\p{N}]+/u', '', mb_strtoupper($value),
        ) ?? $value;

        if ($normalise($import->detected_company_name) === $normalise($company->name)) {
            return null;
        }

        return Check::warning('company_name', __('imports.checks.name_mismatch', [
            'file' => $import->detected_company_name,
            'company' => $company->name,
        ]));
    }

    /**
     * A printed report often states no currency, and every figure depends on
     * which one it is, so the assumption is put in front of the accountant.
     *
     * @param  array<string, mixed>  $summary
     */
    private function currencyStated(Import $import, array $summary): ?Check
    {
        if (($summary['currency_stated'] ?? true) !== false) {
            return null;
        }

        return Check::warning('currency', __('imports.checks.currency_assumed', [
            'currency' => $import->currency,
        ]));
    }

    /**
     * Debit must equal credit — but only for reports that cover every account.
     *
     * The analytic trial balance is normally exported for a hand-picked set of
     * accounts ("Сметка: 401,411,..."), so its two sides are not expected to
     * agree and the row-sum check below carries the weight instead.
     *
     * @param  array<string, mixed>  $summary
     */
    private function balanced(Import $import, array $summary): ?Check
    {
        if ($import->report_type === ReportType::AnalyticalBalance) {
            return null;
        }

        $debit = $summary['totals']['turnover_debit'] ?? null;
        $credit = $summary['totals']['turnover_credit'] ?? null;

        if ($debit === null || $credit === null) {
            return null;
        }

        $difference = round((float) $debit - (float) $credit, 2);

        if (abs($difference) <= 0.02) {
            return Check::ok('balanced', __('imports.checks.balanced', [
                'amount' => number_format((float) $debit, 2, '.', ' '),
            ]));
        }

        return Check::blocking('balanced', __('imports.checks.not_balanced', [
            'debit' => number_format((float) $debit, 2, '.', ' '),
            'credit' => number_format((float) $credit, 2, '.', ' '),
        ]));
    }

    /**
     * The parsed rows must add up to the total the report prints itself.
     *
     * @param  array<string, mixed>  $summary
     */
    private function rowSumMatchesReportTotal(array $summary): ?Check
    {
        $reported = $summary['report_totals']['turnover_debit'] ?? null;
        $parsed = $summary['totals']['turnover_debit'] ?? null;

        if ($reported === null || $parsed === null) {
            return null;
        }

        $difference = round((float) $reported - (float) $parsed, 2);

        if (abs($difference) <= 0.02) {
            return Check::ok('row_sum', __('imports.checks.row_sum_ok'));
        }

        return Check::blocking('row_sum', __('imports.checks.row_sum_mismatch', [
            'reported' => number_format((float) $reported, 2, '.', ' '),
            'parsed' => number_format((float) $parsed, 2, '.', ' '),
        ]));
    }

    /**
     * Reports the accounts an analytic export actually covers, so nobody
     * mistakes a partial file for the full picture.
     *
     * @param  array<string, mixed>  $summary
     */
    private function accountScope(Import $import, array $summary): ?Check
    {
        if ($import->report_type !== ReportType::AnalyticalBalance) {
            return null;
        }

        $accounts = array_keys($summary['report_totals']['accounts'] ?? []);

        if ($accounts === []) {
            return null;
        }

        sort($accounts, SORT_STRING);

        return Check::ok('account_scope', __('imports.checks.account_scope', [
            'count' => count($accounts),
            'accounts' => implode(', ', $accounts),
        ]));
    }

    private function duplicateFile(Import $import, Company $company): ?Check
    {
        $duplicate = Import::query()
            ->where('company_id', $company->getKey())
            ->where('file_hash', $import->file_hash)
            ->where('status', ImportStatus::Imported->value)
            ->whereKeyNot($import->getKey())
            ->first();

        if ($duplicate === null) {
            return null;
        }

        return Check::warning('duplicate', __('imports.checks.duplicate', [
            'date' => $duplicate->imported_at?->format('d.m.Y') ?? '',
        ]));
    }

    private function periodMatchesReportingMonth(Import $import): Check
    {
        if ($import->period_to === null) {
            return Check::warning('period', __('imports.checks.period_missing'));
        }

        $to = CarbonImmutable::parse($import->period_to);

        if ((int) $to->year === $import->period_year && (int) $to->month === $import->period_month) {
            return Check::ok('period', __('imports.checks.period_ok', [
                'period' => $import->periodLabel(),
            ]));
        }

        return Check::warning('period', __('imports.checks.period_mismatch', [
            'period' => $import->periodLabel(),
            'month' => sprintf('%02d.%d', $import->period_month, $import->period_year),
        ]));
    }

    /** Ledger files must cover whole months, otherwise months mix. */
    private function wholeMonths(Import $import): ?Check
    {
        if ($import->report_type !== ReportType::Ledger) {
            return null;
        }

        if ($import->period_from === null || $import->period_to === null) {
            return null;
        }

        $period = new Period(
            CarbonImmutable::parse($import->period_from),
            CarbonImmutable::parse($import->period_to),
        );

        if ($period->isWholeMonths()) {
            return null;
        }

        return Check::warning('whole_months', __('imports.checks.partial_months'));
    }

    /**
     * Reconciles ledger turnovers against the trial balance for the same period.
     *
     * @param  array<string, mixed>  $summary
     */
    private function ledgerAgainstTrialBalance(Import $import, Company $company, array $summary): ?Check
    {
        if ($import->report_type !== ReportType::Ledger) {
            return null;
        }

        if ($import->period_from === null || $import->period_to === null) {
            return null;
        }

        $balance = Import::query()
            ->where('company_id', $company->getKey())
            ->where('report_type', ReportType::TrialBalance->value)
            ->where('status', ImportStatus::Imported->value)
            // Plain where on columns that are already DATE: whereDate wraps
            // them in a cast and takes the index away.
            ->where('period_from', $import->period_from->toDateString())
            ->where('period_to', $import->period_to->toDateString())
            ->latest('id')
            ->first();

        if ($balance === null) {
            return null;
        }

        $expected = (float) ($balance->summary['totals']['turnover_debit'] ?? 0);
        $actual = (float) ($summary['totals']['turnover_debit'] ?? 0);
        $difference = round($expected - $actual, 2);

        if (abs($difference) <= 0.02) {
            return Check::ok('reconciliation', __('imports.checks.reconciled'));
        }

        return Check::warning('reconciliation', __('imports.checks.not_reconciled', [
            'difference' => number_format($difference, 2, '.', ' '),
        ]));
    }
}
