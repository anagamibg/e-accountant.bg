<?php

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Imports\Exceptions\ImportException;
use App\Models\Import;
use App\Notifications\ImportFailed;
use App\Services\ImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Parses a large upload outside the request cycle.
 *
 * Small files are parsed inline so the accountant sees the preview at once;
 * anything bigger runs here, where the CLI memory limit applies.
 */
class ParseImportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /**
     * ImportService::parse() catches everything it can and marks the import
     * failed itself, so a job that actually dies did so for a reason no
     * retry fixes on its heels — it ran out of memory or out of time. A
     * minute between attempts is there so three rounds of the same doomed
     * parse do not take the whole worker with them.
     */
    public int $backoff = 60;

    public function __construct(public readonly int $importId)
    {
        $this->onQueue('imports');
    }

    public function handle(ImportService $imports): void
    {
        $import = Import::query()->find($this->importId);

        // Only queued or in-flight parsing imports should be processed. An
        // already failed (or completed/superseded) import must never be
        // re-armed by a stale or retried queue job.
        if ($import === null || ! in_array($import->status, [ImportStatus::Queued, ImportStatus::Parsing], true)) {
            return;
        }

        $this->ensureMemoryLimit();

        $imports->parse($import);
    }

    /**
     * Defence in depth alongside the worker's `-d memory_limit=1G` flag in
     * routes/console.php: ensures a manually invoked queue worker still gets
     * 1 GB of headroom without lowering an already unlimited (-1) ceiling.
     */
    private function ensureMemoryLimit(): void
    {
        $current = ini_get('memory_limit');

        if ($current === '' || $current === '-1') {
            return;
        }

        if (ini_parse_quantity($current) < 1_073_741_824) {
            ini_set('memory_limit', '1G');
        }
    }

    /**
     * The import does not stay in "parsing" forever.
     *
     * A parse killed for memory or time never reaches ImportService's own
     * catch, so without this the row keeps the status it was given on the
     * way in and the accountant watches a preview screen poll a file that
     * nothing is working on any more.
     */
    public function failed(?Throwable $exception): void
    {
        $import = Import::query()->find($this->importId);

        if ($import === null || $import->status !== ImportStatus::Parsing) {
            return;
        }

        if ($exception !== null) {
            report($exception);
        }

        $import->update([
            'status' => ImportStatus::Failed,
            'error_message' => $exception instanceof ImportException
                ? $exception->getMessage()
                : __('imports.parse_gave_up'),
        ]);

        $import->uploader?->notify(new ImportFailed($import->refresh()));
    }

    /**
     * @return array<int, string>
     */
    public function tags(): array
    {
        return ['import:'.$this->importId];
    }
}
