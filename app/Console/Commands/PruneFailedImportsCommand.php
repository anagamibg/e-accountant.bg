<?php

namespace App\Console\Commands;

use App\Enums\ImportStatus;
use App\Models\Import;
use App\Services\ImportService;
use Illuminate\Console\Command;

/**
 * Clears out uploads that were never published.
 *
 * A file that failed to parse, or that an accountant reviewed and abandoned,
 * otherwise keeps its spreadsheet on disk for good.
 */
class PruneFailedImportsCommand extends Command
{
    protected $signature = 'imports:prune {--days=30 : Age in days after which an unpublished upload is removed}';

    protected $description = 'Remove uploads that were never published';

    public function handle(ImportService $imports): int
    {
        $days = (int) $this->option('days');

        // Include Parsing and Queued so uploads stranded by a fatal worker OOM
        // or SIGKILL do not leak their private-disk files forever.
        $abandoned = Import::query()
            ->whereIn('status', [
                ImportStatus::Failed->value,
                ImportStatus::Parsed->value,
                ImportStatus::Parsing->value,
                ImportStatus::Queued->value,
            ])
            ->where('created_at', '<', now()->subDays($days))
            ->get();

        foreach ($abandoned as $import) {
            $imports->delete($import);
        }

        $this->info(sprintf('Removed %d unpublished upload(s) older than %d days.', $abandoned->count(), $days));

        return self::SUCCESS;
    }
}
