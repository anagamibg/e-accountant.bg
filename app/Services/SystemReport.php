<?php

namespace App\Services;

use App\Models\Import;
use App\Support\Emails;
use App\Support\Version;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * What the portal is running on.
 *
 * Nothing here is a setting; it is the state of the machine and the state of
 * the queue, gathered in one place so that a question like "is mail actually
 * going out" or "how much disk is left" does not need an SSH session.
 */
class SystemReport
{
    /** @return array<string, mixed> */
    public function all(): array
    {
        return [
            'app' => $this->app(),
            'runtime' => $this->runtime(),
            'storage' => $this->storage(),
            'queue' => $this->queue(),
        ];
    }

    /** @return array<string, mixed> */
    private function app(): array
    {
        return [
            ...Version::all(),
            'environment' => app()->environment(),
            'debug' => (bool) config('app.debug'),
            'url' => (string) config('app.url'),
            'timezone' => (string) config('app.timezone'),
            'locale' => (string) config('app.locale'),
        ];
    }

    /** @return array<string, mixed> */
    private function runtime(): array
    {
        return [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'database' => $this->databaseVersion(),
            'driver' => (string) config('database.default'),
            'queue' => (string) config('queue.default'),
            'cache' => (string) config('cache.default'),
            'session' => (string) config('session.driver'),
            'mail_transport' => (string) config('mail.default'),
            'mail_enabled' => Emails::enabled(),
            // The one that silently turns a portal into a test rig: a
            // transport that writes to a file delivers nothing.
            'mail_delivers' => ! in_array(config('mail.default'), ['log', 'array', 'null'], true),
            'opcache' => function_exists('opcache_get_status') && is_array(@opcache_get_status(false)),
            'max_upload_mb' => $this->bytesFromIni('upload_max_filesize') / 1048576,
            'memory_limit' => (string) ini_get('memory_limit'),
        ];
    }

    /** @return array<string, mixed> */
    private function storage(): array
    {
        $path = base_path();

        return Cache::remember('system.storage', now()->addMinutes(10), fn (): array => [
            'database_bytes' => $this->databaseBytes(),
            'files_bytes' => $this->uploadedBytes(),
            'log_bytes' => File::exists(storage_path('logs/laravel.log'))
                ? File::size(storage_path('logs/laravel.log'))
                : 0,
            'disk_free_bytes' => (int) max(0, (float) (disk_free_space($path) ?: 0)),
            'disk_total_bytes' => (int) max(0, (float) (disk_total_space($path) ?: 0)),
        ]);
    }

    /** @return array<string, int> */
    private function queue(): array
    {
        return [
            'pending' => (int) DB::table('jobs')->count(),
            'failed' => (int) DB::table('failed_jobs')->count(),
            'imports_waiting' => Import::query()->whereIn('status', ['queued', 'parsing'])->count(),
            'imports_failed' => Import::query()->where('status', 'failed')->count(),
        ];
    }

    private function databaseVersion(): string
    {
        try {
            $row = DB::selectOne('select version() as version');

            return is_object($row) && property_exists($row, 'version')
                ? (string) $row->version
                : '';
        } catch (Throwable) {
            return '';
        }
    }

    private function databaseBytes(): int
    {
        try {
            $row = DB::selectOne(
                'select sum(data_length + index_length) as bytes
                 from information_schema.tables where table_schema = database()'
            );

            return is_object($row) && property_exists($row, 'bytes')
                ? (int) $row->bytes
                : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /** Everything the accountants have uploaded, on the private disk. */
    private function uploadedBytes(): int
    {
        $disk = Storage::disk('private');
        $total = 0;

        foreach ($disk->allFiles('companies') as $file) {
            $total += $disk->size($file);
        }

        return $total;
    }

    private function bytesFromIni(string $key): float
    {
        $value = (string) ini_get($key);

        if ($value === '') {
            return 0;
        }

        $unit = strtolower(substr($value, -1));
        $number = (float) $value;

        return match ($unit) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
