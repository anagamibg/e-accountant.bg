<?php

namespace App\Services;

use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Imports\Exceptions\ImportException;
use App\Imports\ParserRegistry;
use App\Imports\Support\ParseResult;
use App\Imports\Support\ReportReader;
use App\Imports\Validation\ImportChecks;
use App\Models\Account;
use App\Models\AnalyticalBalanceLine;
use App\Models\Company;
use App\Models\Import;
use App\Models\LedgerEntry;
use App\Models\TrialBalanceLine;
use App\Models\User;
use App\Notifications\ImportFailed;
use App\Support\AccountGroups;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Stores, parses and publishes uploaded accounting reports.
 *
 * The flow has three steps so that nothing reaches a client dashboard by
 * accident:
 *
 *  1. store()   keeps the file, validates its container and (for small files)
 *               sniffs its first rows.
 *  2. parse()   reads the whole sheet into staging rows and collects checks
 *               atomically before exposing the import as Parsed.
 *  3. confirm() publishes the data, supersedes what it replaces and bumps the
 *               company's data version so cached figures are recalculated.
 */
class ImportService
{
    /** Max absolute value fitting MariaDB decimal(16,2). */
    private const MAX_MONEY = 99_999_999_999_999.99;

    /** Max absolute value fitting MariaDB decimal(16,3). */
    private const MAX_QUANTITY = 9_999_999_999_999.999;

    /** Byte cap for TEXT columns (MariaDB TEXT holds 65,535 bytes). */
    private const MAX_TEXT_BYTES = 60_000;

    public function __construct(
        private readonly ParserRegistry $registry,
        private readonly ImportChecks $checks,
        private readonly SupersedeService $supersede,
    ) {}

    /**
     * Reports whether an uploaded file is small enough (both on disk and
     * uncompressed) to be sniffed and parsed synchronously in the web worker.
     */
    public function shouldParseSynchronously(string $path, int $fileSize): bool
    {
        $syncMaxBytes = (int) config('accounting.upload.sync_parse_max_bytes', 2_097_152);

        return $fileSize <= $syncMaxBytes && ReportReader::fitsSyncBudget($path);
    }

    /**
     * Saves an uploaded file and records what the first rows say it is.
     *
     * Container validation and synchronous sniffing run on PHP's temporary
     * upload file before persisting to the private disk so even a fatal OOM or
     * timeout cannot leave an unindexed orphan file behind. Files exceeding
     * sync_parse_max_bytes or sync_max_uncompressed_bytes skip inline sniffing
     * and defer to ParseImportJob (1 GB CLI worker).
     *
     * @throws ImportException when the container is invalid or no parser recognises the file
     */
    public function store(
        Company $company,
        User $uploader,
        UploadedFile $file,
        int $year,
        int $month,
    ): Import {
        $tempPath = $file->getRealPath();

        if ($tempPath === false || ! is_file($tempPath)) {
            throw new ImportException(__('imports.errors.store_failed'));
        }

        ReportReader::validateContainer($tempPath);

        $fileSize = (int) ($file->getSize() ?: filesize($tempPath));
        $sourceSystem = null;
        $reportType = null;
        $meta = null;

        if ($this->shouldParseSynchronously($tempPath, $fileSize)) {
            $head = ReportReader::head($tempPath, (int) config('accounting.upload.head_rows', 30));
            $parser = $this->registry->detectOrFail($head);
            $meta = $parser->meta($head);
            $sourceSystem = $parser->source();
            $reportType = $parser->type();
        }

        $fileHash = (string) hash_file('sha256', $tempPath);
        $path = $file->store("companies/{$company->getKey()}/imports", 'private');

        if ($path === false) {
            throw new ImportException(__('imports.errors.store_failed'));
        }

        try {
            return Import::create([
                'company_id' => $company->getKey(),
                'uploaded_by' => $uploader->getKey(),
                'source_system' => $sourceSystem,
                'report_type' => $reportType,
                'status' => ImportStatus::Queued,
                'period_year' => $year,
                'period_month' => $month,
                'period_from' => $meta?->periodFrom,
                'period_to' => $meta?->periodTo,
                'detected_company_name' => self::clip($meta?->companyName, 255),
                'detected_eik' => self::clip($meta?->eik, 20),
                'currency' => self::clip($meta !== null ? $meta->currency : (string) config('accounting.display_currency', 'EUR'), 3) ?? 'EUR',
                'original_filename' => DocumentLibrary::safeName($file->getClientOriginalName(), 'upload'),
                'file_path' => $path,
                'file_size' => $fileSize,
                'file_hash' => $fileHash,
            ]);
        } catch (Throwable $exception) {
            Storage::disk('private')->delete($path);

            throw $exception;
        }
    }

    /**
     * Reads the whole file into staging rows and computes validation checks
     * before transitioning the import to Parsed in a single atomic save.
     *
     * Safe to run again: previous rows for the import are removed first, so a
     * re-parse after a parser fix is a single command.
     */
    public function parse(Import $import): Import
    {
        $import->update(['status' => ImportStatus::Parsing, 'error_message' => null]);

        try {
            $absolute = Storage::disk('private')->path($import->file_path);

            // Detected from the full grid rather than from a second read of
            // the head: every parser recognises a file from its first dozen
            // rows, and the head is the top of this. Reading twice cost a
            // print-out a whole extra pass over the document.
            $grid = ReportReader::full($absolute);
            $parser = $this->registry->detectOrFail($grid);

            $this->clearRows($import);

            $result = $parser->parse($grid);

            // Populate detected metadata in memory so writeRows() and
            // ImportChecks::run() see the authoritative values without yet
            // exposing status = Parsed to a concurrent confirm() request.
            $import->fill([
                'source_system' => $parser->source(),
                'report_type' => $parser->type(),
                'period_from' => $result->meta->periodFrom,
                'period_to' => $result->meta->periodTo,
                'detected_company_name' => self::clip($result->meta->companyName, 255),
                'detected_eik' => self::clip($result->meta->eik, 20),
                'currency' => self::clip($result->meta->currency, 3) ?? 'EUR',
            ]);

            $summary = $this->writeRows($import, $result);

            $checks = $this->checks->run($import, $import->company, $summary);
            $summary['checks'] = array_map(fn ($check): array => $check->toArray(), $checks);
            $summary['blocking'] = collect($checks)->contains(fn ($check): bool => $check->isBlocking());

            $import->fill([
                'status' => ImportStatus::Parsed,
                'row_count' => $summary['row_count'],
                'header_map' => $result->headerMap,
                'summary' => $summary,
            ])->save();
        } catch (Throwable $exception) {
            report($exception);

            $this->clearRows($import);

            $import->update([
                'status' => ImportStatus::Failed,
                'error_message' => ImportException::safeMessage($exception, 'imports.errors.parse_failed'),
            ]);

            $import->uploader?->notify(new ImportFailed($import->refresh()));
        }

        return $import->refresh();
    }

    /**
     * Publishes a parsed import.
     *
     * Runs in a short transaction locked on the parent company row first so
     * concurrent publishes and deletes for the same company are serialised and
     * supersede chains cannot race.
     *
     * @throws DomainException when the import is not awaiting confirmation or has blocking checks
     */
    public function confirm(Import $import): Import
    {
        DB::transaction(function () use ($import): void {
            $company = Company::query()
                ->whereKey($import->company_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked = Import::query()
                ->whereKey($import->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== ImportStatus::Parsed) {
                throw new DomainException(__('imports.errors.not_confirmable'));
            }

            if (
                ! is_array($locked->summary)
                || ! array_key_exists('blocking', $locked->summary)
                || (bool) $locked->summary['blocking']
            ) {
                throw new DomainException(__('imports.errors.blocked'));
            }

            $locked->update([
                'status' => ImportStatus::Imported,
                'imported_at' => now(),
            ]);

            $this->supersede->apply($locked);
            $this->syncAccounts($locked);

            $company->bumpDataVersion();
        });

        return $import->refresh();
    }

    /**
     * Removes an import and everything derived from it.
     *
     * Only the newest import of a chain may be deleted, checked inside a
     * transaction locked on the parent company row so a racing confirm()
     * cannot supersede the import after the check passes.
     *
     * @throws DomainException when the import has already been superseded whole or in part
     */
    public function delete(Import $import): void
    {
        $filePath = null;

        DB::transaction(function () use ($import, &$filePath): void {
            $company = Company::query()
                ->whereKey($import->company_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked = Import::query()
                ->whereKey($import->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            throw_unless(
                $locked->isNewestInChain(),
                new DomainException('Only the newest upload of a period can be deleted.'),
            );

            $this->supersede->revert($locked);
            $this->clearRows($locked);

            $filePath = $locked->file_path;
            $locked->delete();
            $company->bumpDataVersion();
        });

        if (is_string($filePath) && $filePath !== '') {
            Storage::disk('private')->delete($filePath);
        }
    }

    /**
     * Writes parsed rows in batches and returns the summary for the preview.
     *
     * @return array<string, mixed>
     */
    private function writeRows(Import $import, ParseResult $result): array
    {
        $type = $import->report_type;

        if ($type === null) {
            throw new ImportException(__('imports.errors.unrecognised'));
        }

        $table = $this->tableFor($type);
        $batchSize = (int) config('accounting.upload.insert_batch', 1000);

        $batch = [];
        $count = 0;
        $totals = [
            'opening_debit' => 0.0, 'opening_credit' => 0.0,
            'turnover_debit' => 0.0, 'turnover_credit' => 0.0,
            'closing_debit' => 0.0, 'closing_credit' => 0.0,
        ];
        $accounts = [];

        foreach ($result->rows as $row) {
            $row = $this->normaliseRow($row, $type);
            $row['import_id'] = $import->getKey();
            $row['company_id'] = $import->company_id;

            if (isset($row['analytic_levels'])) {
                $row['analytic_levels'] = json_encode($row['analytic_levels'], JSON_UNESCAPED_UNICODE);
            }

            $this->accumulate($totals, $row, $type);
            $accounts[(string) $row['account_code']] ??= $row['account_name'] ?? null;

            $batch[] = $row;
            $count++;

            if (count($batch) >= $batchSize) {
                DB::table($table)->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table($table)->insert($batch);
        }

        return [
            'row_count' => $count,
            'totals' => array_map(static fn (float $value): float => round($value, 2), $totals),
            'report_totals' => $this->reportTotals($result, $type),
            'accounts' => $accounts,
            'period' => [
                'from' => $result->meta->periodFrom?->toDateString(),
                'to' => $result->meta->periodTo?->toDateString(),
            ],
            'currency_stated' => $result->meta->currencyStated,
        ];
    }

    /**
     * Clips string fields to their exact schema widths and rejects non-finite
     * or out-of-range decimals before bulk insert so MariaDB strict mode never
     * raises a QueryException carrying raw SQL.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normaliseRow(array $row, ReportType $type): array
    {
        $row['account_code'] = self::clip(isset($row['account_code']) ? (string) $row['account_code'] : null, 20) ?? '';

        if ($type === ReportType::TrialBalance) {
            $row['account_name'] = self::clip(isset($row['account_name']) ? (string) $row['account_name'] : null, 255);

            foreach (['opening_debit', 'opening_credit', 'turnover_debit', 'turnover_credit', 'closing_debit', 'closing_credit'] as $field) {
                $row[$field] = self::boundedDecimal((float) ($row[$field] ?? 0.0), self::MAX_MONEY, 2);
            }

            return $row;
        }

        if ($type === ReportType::AnalyticalBalance) {
            $row['analytic_path'] = self::clip(isset($row['analytic_path']) ? (string) $row['analytic_path'] : null, 500);
            $row['analytic_group'] = self::clip(isset($row['analytic_group']) ? (string) $row['analytic_group'] : null, 255);
            $row['analytic_name'] = self::clip(isset($row['analytic_name']) ? (string) $row['analytic_name'] : null, 255);

            foreach (['opening_debit', 'opening_credit', 'turnover_debit', 'turnover_credit', 'closing_debit', 'closing_credit'] as $field) {
                $row[$field] = self::boundedDecimal((float) ($row[$field] ?? 0.0), self::MAX_MONEY, 2);
            }

            return $row;
        }

        if ($type === ReportType::Ledger) {
            $row['doc_type'] = self::clip(isset($row['doc_type']) ? (string) $row['doc_type'] : null, 20);
            $row['doc_number'] = self::clip(isset($row['doc_number']) ? (string) $row['doc_number'] : null, 50);
            $row['contra_account_code'] = self::clip(isset($row['contra_account_code']) ? (string) $row['contra_account_code'] : null, 20);
            $row['contra_analytic'] = self::clip(isset($row['contra_analytic']) ? (string) $row['contra_analytic'] : null, 500);
            $row['leading_analytic'] = self::clip(isset($row['leading_analytic']) ? (string) $row['leading_analytic'] : null, 500);
            $row['comment'] = self::clipBytes(isset($row['comment']) ? (string) $row['comment'] : null, self::MAX_TEXT_BYTES);

            foreach (['qty_debit', 'qty_credit', 'qty_balance'] as $field) {
                $row[$field] = self::boundedDecimal((float) ($row[$field] ?? 0.0), self::MAX_QUANTITY, 3);
            }

            foreach (['debit', 'credit', 'running_balance'] as $field) {
                $row[$field] = self::boundedDecimal((float) ($row[$field] ?? 0.0), self::MAX_MONEY, 2);
            }
        }

        return $row;
    }

    private static function clip(?string $value, int $maxChars): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr($value, 0, $maxChars, 'UTF-8');
    }

    private static function clipBytes(?string $value, int $maxBytes): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strcut($value, 0, $maxBytes, 'UTF-8');
    }

    private static function boundedDecimal(float $value, float $maxAbs, int $precision): float
    {
        if (! is_finite($value) || abs($value) > $maxAbs) {
            throw new ImportException(__('imports.errors.amount_out_of_range'));
        }

        return round($value, $precision);
    }

    /**
     * @param  array<string, float>  $totals
     * @param  array<string, mixed>  $row
     */
    private function accumulate(array &$totals, array $row, ReportType $type): void
    {
        if ($type === ReportType::Ledger) {
            $totals['turnover_debit'] += (float) ($row['debit'] ?? 0);
            $totals['turnover_credit'] += (float) ($row['credit'] ?? 0);

            return;
        }

        foreach ($totals as $key => $value) {
            $totals[$key] = $value + (float) ($row[$key] ?? 0);
        }
    }

    /**
     * Figures the report prints on its own total row, for cross-checking.
     *
     * @return array<string, float>
     */
    private function reportTotals(ParseResult $result, ReportType $type): array
    {
        $totals = $result->totals->all();

        if ($type === ReportType::TrialBalance) {
            return $totals['report'] ?? [];
        }

        $accounts = $totals['accounts'] ?? [];
        $debit = 0.0;
        $credit = 0.0;

        foreach ($accounts as $amounts) {
            $debit += (float) ($amounts['turnover_debit'] ?? $amounts['debit'] ?? 0);
            $credit += (float) ($amounts['turnover_credit'] ?? $amounts['credit'] ?? 0);
        }

        return [
            'turnover_debit' => round($debit, 2),
            'turnover_credit' => round($credit, 2),
            'accounts' => $accounts,
        ];
    }

    /** Adds any newly seen account codes to the company's chart of accounts. */
    private function syncAccounts(Import $import): void
    {
        $names = $import->summary['accounts'] ?? [];

        if ($names === []) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($names as $code => $name) {
            $code = self::clip((string) $code, 20) ?? '';
            $resolvedName = is_string($name) && $name !== '' ? $name : AccountGroups::fallbackName($code);

            $rows[] = [
                'company_id' => $import->company_id,
                'code' => $code,
                'name' => self::clip($resolvedName, 255),
                'class' => Account::classFor($code),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // Chunk below MariaDB's 65,535 bound-parameter ceiling (6 columns/row).
        $batchSize = min(1000, max(1, (int) config('accounting.upload.insert_batch', 1000)));

        foreach (array_chunk($rows, $batchSize) as $chunk) {
            Account::query()->upsert($chunk, ['company_id', 'code'], ['name', 'class', 'updated_at']);
        }
    }

    private function clearRows(Import $import): void
    {
        TrialBalanceLine::query()->where('import_id', $import->getKey())->delete();
        AnalyticalBalanceLine::query()->where('import_id', $import->getKey())->delete();
        LedgerEntry::query()->where('import_id', $import->getKey())->delete();
    }

    private function tableFor(ReportType $type): string
    {
        return match ($type) {
            ReportType::TrialBalance => 'trial_balance_lines',
            ReportType::AnalyticalBalance => 'analytical_balance_lines',
            ReportType::Ledger => 'ledger_entries',
            ReportType::Payroll => throw new ImportException(__('imports.errors.unrecognised')),
        };
    }
}
