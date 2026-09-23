<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Nightly backup of the database and the uploaded spreadsheets.
 *
 * Client files are the one thing the portal cannot regenerate, so they are
 * archived alongside the dump rather than trusting the database alone.
 */
class BackupDatabaseCommand extends Command
{
    protected $signature = 'backup:run {--keep= : How many days of backups to retain (defaults to config backup.keep_days)}';

    protected $description = 'Dump the database and archive the uploaded files';

    public function handle(): int
    {
        $directory = (string) config('backup.path', base_path('../backups'));
        File::ensureDirectoryExists($directory, 0700, true);
        chmod($directory, 0700);

        $stamp = now()->format('Y-m-d_His');
        $database = config('database.connections.mysql.database');

        $dump = "{$directory}/db-{$stamp}.sql.gz";
        // Run under bash with pipefail and umask 077 so a failing mysqldump
        // cannot be masked by gzip exiting 0, and the archive is owner-only
        // from the first byte written on a shared VPS.
        $dumpPipeline = sprintf(
            'umask 077; mysqldump --single-transaction --quick --default-character-set=utf8mb4 -h%s -P%s -u%s %s | gzip > %s',
            escapeshellarg((string) config('database.connections.mysql.host')),
            escapeshellarg((string) config('database.connections.mysql.port')),
            escapeshellarg((string) config('database.connections.mysql.username')),
            escapeshellarg((string) $database),
            escapeshellarg($dump),
        );

        // The password goes through the environment rather than as -p on the
        // command line. argv is world-readable in /proc on a VPS shared with
        // other tenants, and this runs at a predictable time every night.
        $password = (string) config('database.connections.mysql.password');

        $process = (new Process(['bash', '-o', 'pipefail', '-c', $dumpPipeline]))->setTimeout(1800);

        if ($password !== '') {
            $process->setEnv(['MYSQL_PWD' => $password]);
        }

        $process->run();

        if (! $process->isSuccessful() || ! File::exists($dump) || File::size($dump) === 0) {
            File::delete($dump);
            $error = trim($process->getErrorOutput());
            $this->error('Database dump failed: '.$error);
            Log::error('Database backup dump failed', [
                'exit_code' => $process->getExitCode(),
                'error' => Str::limit($error, 500),
            ]);

            return self::FAILURE;
        }

        chmod($dump, 0600);
        $this->info("Database dumped to {$dump}");

        $files = "{$directory}/files-{$stamp}.tar.gz";
        $storage = storage_path('app/private/companies');

        if (File::isDirectory($storage)) {
            $tarCommand = sprintf(
                'umask 077; tar -czf %s -C %s companies',
                escapeshellarg($files),
                escapeshellarg(storage_path('app/private')),
            );

            $archive = (new Process(['bash', '-o', 'pipefail', '-c', $tarCommand]))->setTimeout(1800);

            $archive->run();

            if (! $archive->isSuccessful() || ! File::exists($files) || File::size($files) === 0) {
                File::delete($files);
                $error = trim($archive->getErrorOutput());
                $this->error('File archive failed: '.$error);
                Log::error('File backup archive failed', [
                    'exit_code' => $archive->getExitCode(),
                    'error' => Str::limit($error, 500),
                ]);

                return self::FAILURE;
            }

            chmod($files, 0600);
            $this->info("Uploaded files archived to {$files}");
        }

        $this->prune($directory, $this->resolveKeepDays());

        return self::SUCCESS;
    }

    private function resolveKeepDays(): int
    {
        $option = $this->option('keep');

        if (is_scalar($option) && (string) $option !== '') {
            return max(1, (int) $option);
        }

        return max(1, (int) config('backup.keep_days', 14));
    }

    private function prune(string $directory, int $keepDays): void
    {
        $cutoff = now()->subDays($keepDays)->getTimestamp();
        $removed = 0;

        foreach (File::files($directory) as $file) {
            if ($file->getMTime() < $cutoff) {
                File::delete($file->getPathname());
                $removed++;
            }
        }

        if ($removed > 0) {
            $this->info("Removed {$removed} backup(s) older than {$keepDays} days.");
        }
    }
}
