<?php

namespace App\Services;

use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Models\Import;
use App\Models\LedgerEntry;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Keeps exactly one version of every period published.
 *
 * Accountants re-export and re-upload the same period routinely — after a
 * correction, or because the monthly file now covers a longer range. Without
 * bookkeeping the portal would double-count those rows, so publishing a new
 * import always retires what it replaces.
 *
 * Snapshots (trial balances) are replaced whole: a newer file for exactly the
 * same period wins. The ledger is replaced row by row, because a six-month
 * file may partly overlap with an earlier one.
 */
class SupersedeService
{
    /** Retires older data that the newly published import replaces. */
    public function apply(Import $import): void
    {
        match ($import->report_type) {
            ReportType::TrialBalance, ReportType::AnalyticalBalance => $this->supersedeSnapshots($import),
            ReportType::Ledger => $this->supersedeLedger($import),
            ReportType::Payroll, null => null,
        };
    }

    /**
     * Restores the state that existed before the import was published.
     *
     * Even though ImportService::delete() refuses to remove an import that has
     * been superseded whole or in part, revert() still refuses to restore rows
     * or snapshots for dates already covered by another active import — and
     * re-points such rows to the covering import so deleting $import never lets
     * ON DELETE SET NULL reactivate them.
     */
    public function revert(Import $import): void
    {
        if ($import->report_type === ReportType::Ledger) {
            $this->revertLedger($import);

            return;
        }

        $this->revertSnapshots($import);
    }

    /** A snapshot for the same period and type replaces its predecessors. */
    private function supersedeSnapshots(Import $import): void
    {
        if ($import->report_type === null || $import->period_from === null || $import->period_to === null) {
            return;
        }

        Import::query()
            ->where('company_id', $import->company_id)
            ->where('report_type', $import->report_type->value)
            ->where('status', ImportStatus::Imported->value)
            ->whereKeyNot($import->getKey())
            // Plain where on columns that are already DATE: whereDate wraps
            // them in a cast, and this runs inside the publish transaction.
            ->where('period_from', $import->period_from->toDateString())
            ->where('period_to', $import->period_to->toDateString())
            ->update([
                'status' => ImportStatus::Superseded->value,
                'superseded_by_id' => $import->getKey(),
            ]);
    }

    /**
     * Ledger rows of already-published imports inside the new file's date range
     * stop counting.
     *
     * Restricting to ImportStatus::Imported keeps staged rows of unconfirmed
     * uploads (Parsed/Queued/Failed) untouched, so confirming one file in a
     * multi-file batch never poisons another waiting to be confirmed.
     */
    private function supersedeLedger(Import $import): void
    {
        if ($import->period_from === null || $import->period_to === null) {
            return;
        }

        $publishedIds = Import::query()
            ->where('company_id', $import->company_id)
            ->where('report_type', ReportType::Ledger->value)
            ->where('status', ImportStatus::Imported->value)
            ->whereKeyNot($import->getKey())
            ->pluck('id')
            ->all();

        if ($publishedIds === []) {
            return;
        }

        LedgerEntry::query()
            ->where('company_id', $import->company_id)
            ->whereIn('import_id', $publishedIds)
            ->whereNull('superseded_by_import_id')
            ->whereBetween('entry_date', [
                $import->period_from->toDateString(),
                $import->period_to->toDateString(),
            ])
            ->update(['superseded_by_import_id' => $import->getKey()]);

        // An older ledger file whose rows are now entirely superseded is
        // marked as such so it disappears from the client's document list.
        //
        // One statement rather than a select and an update per older file:
        // this runs inside the publish transaction, holding a lock on the
        // company and import rows.
        Import::query()
            ->whereIn('id', $publishedIds)
            ->whereNotExists(fn (QueryBuilder $rows) => $rows
                ->selectRaw('1')
                ->from('ledger_entries')
                ->whereColumn('ledger_entries.import_id', 'imports.id')
                ->whereNull('ledger_entries.superseded_by_import_id')
            )
            ->update([
                'status' => ImportStatus::Superseded->value,
                'superseded_by_id' => $import->getKey(),
            ]);
    }

    private function revertLedger(Import $import): void
    {
        $otherActiveLedgers = Import::query()
            ->where('company_id', $import->company_id)
            ->where('report_type', ReportType::Ledger->value)
            ->where('status', ImportStatus::Imported->value)
            ->whereKeyNot($import->getKey())
            ->whereNotNull('period_from')
            ->whereNotNull('period_to')
            ->orderByDesc('id')
            ->get(['id', 'period_from', 'period_to']);

        // Re-point any superseded rows whose dates are already covered by a
        // newer active ledger before clearing the rest, so neither revert()
        // nor the FK's ON DELETE SET NULL can reactivate overlapping dates.
        foreach ($otherActiveLedgers as $active) {
            if ($active->period_from === null || $active->period_to === null) {
                continue;
            }

            LedgerEntry::query()
                ->where('company_id', $import->company_id)
                ->where('import_id', '!=', $active->getKey())
                ->where('superseded_by_import_id', $import->getKey())
                ->whereBetween('entry_date', [
                    $active->period_from->toDateString(),
                    $active->period_to->toDateString(),
                ])
                ->update(['superseded_by_import_id' => $active->getKey()]);
        }

        LedgerEntry::query()
            ->where('company_id', $import->company_id)
            ->where('superseded_by_import_id', $import->getKey())
            ->update(['superseded_by_import_id' => null]);

        $predecessors = Import::query()
            ->where('superseded_by_id', $import->getKey())
            ->get(['id']);

        foreach ($predecessors as $predecessor) {
            $hasActiveRows = LedgerEntry::query()
                ->where('import_id', $predecessor->getKey())
                ->whereNull('superseded_by_import_id')
                ->exists();

            $replacementId = $hasActiveRows
                ? null
                : LedgerEntry::query()
                    ->where('import_id', $predecessor->getKey())
                    ->whereNotNull('superseded_by_import_id')
                    ->max('superseded_by_import_id');

            if ($replacementId !== null) {
                Import::query()
                    ->whereKey($predecessor->getKey())
                    ->update([
                        'status' => ImportStatus::Superseded->value,
                        'superseded_by_id' => (int) $replacementId,
                    ]);
            } else {
                Import::query()
                    ->whereKey($predecessor->getKey())
                    ->update([
                        'status' => ImportStatus::Imported->value,
                        'superseded_by_id' => null,
                    ]);
            }
        }

        // A ledger import superseded across multiple later uploads carries
        // only the final upload's id in superseded_by_id. Deleting an earlier
        // partial superseder restores some of its rows without matching
        // superseded_by_id above, so bring any Superseded ledger that now has
        // active rows back to Imported.
        Import::query()
            ->where('company_id', $import->company_id)
            ->where('report_type', ReportType::Ledger->value)
            ->where('status', ImportStatus::Superseded->value)
            ->whereKeyNot($import->getKey())
            ->whereExists(fn (QueryBuilder $rows) => $rows
                ->selectRaw('1')
                ->from('ledger_entries')
                ->whereColumn('ledger_entries.import_id', 'imports.id')
                ->whereNull('ledger_entries.superseded_by_import_id')
            )
            ->update([
                'status' => ImportStatus::Imported->value,
                'superseded_by_id' => null,
            ]);
    }

    private function revertSnapshots(Import $import): void
    {
        $coveringId = null;

        if ($import->report_type !== null && $import->period_from !== null && $import->period_to !== null) {
            $coveringId = Import::query()
                ->where('company_id', $import->company_id)
                ->where('report_type', $import->report_type->value)
                ->where('status', ImportStatus::Imported->value)
                ->whereKeyNot($import->getKey())
                ->where('period_from', $import->period_from->toDateString())
                ->where('period_to', $import->period_to->toDateString())
                ->orderByDesc('id')
                ->value('id');
        }

        if ($coveringId !== null) {
            Import::query()
                ->where('superseded_by_id', $import->getKey())
                ->update([
                    'superseded_by_id' => (int) $coveringId,
                    'status' => ImportStatus::Superseded->value,
                ]);

            return;
        }

        Import::query()
            ->where('superseded_by_id', $import->getKey())
            ->update([
                'superseded_by_id' => null,
                'status' => ImportStatus::Imported->value,
            ]);
    }
}
