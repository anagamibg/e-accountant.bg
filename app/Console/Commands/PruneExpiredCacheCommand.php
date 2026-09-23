<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use SplFileInfo;
use Symfony\Component\Finder\Finder;

/**
 * Deletes cache entries that have expired and will never be read again.
 *
 * Neither store Laravel offers here collects its own garbage: both drop an
 * expired entry when that exact key is read a second time, and a metric key
 * carries the company's data_version — so the moment an accountant publishes,
 * every key of the previous version becomes something that will never be read
 * and therefore never be removed. The database store leaves rows; the file
 * store leaves files, which is the same problem with inodes instead.
 *
 * The TTL is six hours, so a daily sweep keeps either of them to about a day
 * of live entries.
 */
class PruneExpiredCacheCommand extends Command
{
    protected $signature = 'cache:prune-expired';

    protected $description = 'Delete cache entries that have expired and will never be read again';

    public function handle(): int
    {
        $store = (string) config('cache.default');

        $removed = match ($store) {
            'database' => $this->pruneDatabase(),
            'file' => $this->pruneFiles(),
            default => null,
        };

        if ($removed === null) {
            $this->info("Nothing to sweep: the cache store is [{$store}].");
        } else {
            $this->info("Removed {$removed} expired cache entr(y/ies) from the [{$store}] store.");
        }

        $staleArchives = $this->pruneTemporaryArchives();

        if ($staleArchives > 0) {
            $this->info("Removed {$staleArchives} stale temporary archive(s).");
        }

        return self::SUCCESS;
    }

    /**
     * Sweeps temporary ZIP files left behind by interrupted archive builds.
     */
    private function pruneTemporaryArchives(): int
    {
        $tmpDir = Storage::disk('private')->path('tmp');

        if (! is_dir($tmpDir)) {
            return 0;
        }

        $cutoff = now()->subHour()->getTimestamp();
        $removed = 0;

        foreach (Finder::create()->files()->in($tmpDir)->depth(0)->name('ea-documents-*') as $file) {
            $path = $file->getPathname();

            if (is_link($path)) {
                continue;
            }

            if ($file->getMTime() < $cutoff && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function pruneDatabase(): int
    {
        /** @var array<string, mixed> $store */
        $store = config('cache.stores.database', []);

        return DB::connection($store['connection'] ?? null)
            ->table($store['table'] ?? 'cache')
            ->where('expiration', '<=', now()->getTimestamp())
            ->delete();
    }

    /**
     * The expiry is the first ten characters of the file; see
     * Illuminate\Cache\FileStore::getPayload().
     */
    private function pruneFiles(): int
    {
        $path = (string) config('cache.stores.file.path', storage_path('framework/cache/data'));

        if (! is_dir($path)) {
            return 0;
        }

        $now = now()->getTimestamp();
        $removed = 0;

        foreach (Finder::create()->files()->in($path)->ignoreDotFiles(true) as $file) {
            if ($this->hasExpired($file, $now)) {
                @unlink($file->getPathname());
                $removed++;
            }
        }

        $this->removeEmptyDirectories($path);

        return $removed;
    }

    private function hasExpired(SplFileInfo $file, int $now): bool
    {
        $handle = @fopen($file->getPathname(), 'rb');

        if ($handle === false) {
            return false;
        }

        $expiry = fread($handle, 10);
        fclose($handle);

        // A file being written as this reads it is not an expired one; only
        // ten digits that have already passed count.
        return is_string($expiry)
            && preg_match('/^\d{10}$/', $expiry) === 1
            && (int) $expiry <= $now;
    }

    /** The store nests two levels of directories; empty ones are litter too. */
    private function removeEmptyDirectories(string $path): void
    {
        foreach (Finder::create()->directories()->in($path)->depth('< 2')->sortByName()->reverseSorting() as $directory) {
            if (Finder::create()->in($directory->getPathname())->hasResults() === false) {
                @rmdir($directory->getPathname());
            }
        }
    }
}
