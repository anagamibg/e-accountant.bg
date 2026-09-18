<?php

namespace App\Support;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Per-company cache storage with key tracking so erasing a company purges its
 * cached financial aggregates across every cache driver (file, database, array).
 */
final class CompanyCache
{
    private const MAX_TRACKED_KEYS = 2000;

    /**
     * Plain-array envelope key used to distinguish a cached `null` result (such
     * as DashboardMetrics::flowsPeriod()) from a cache miss while staying
     * compatible with serializable_classes=false.
     */
    private const VALUE_KEY = '__company_cache_value';

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public static function remember(
        Company $company,
        string $suffix,
        DateTimeInterface|int $ttl,
        Closure $callback,
    ): mixed {
        $key = $company->cacheKey($suffix);
        $cached = Cache::get($key);

        if (is_array($cached) && array_key_exists(self::VALUE_KEY, $cached)) {
            return $cached[self::VALUE_KEY];
        }

        $value = $callback();

        Cache::put($key, [self::VALUE_KEY => $value], $ttl);
        self::track($company, $key, $ttl);

        return $value;
    }

    /**
     * Removes every cached aggregate associated with the given company.
     */
    public static function purge(Company $company): void
    {
        $indexKey = self::indexKey($company);
        $tracked = Cache::get($indexKey);

        if (is_array($tracked)) {
            foreach ($tracked as $key) {
                if (is_string($key) && $key !== '') {
                    Cache::forget($key);
                }
            }
        }

        Cache::forget($indexKey);
        Cache::forget($company->cacheKey('doc_types'));

        $store = Cache::store()->getStore();

        if ($store instanceof DatabaseStore) {
            $prefix = $store->getPrefix()."company:{$company->getKey()}:";
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix).'%';
            $driver = Cache::getDefaultDriver();
            $table = (string) config("cache.stores.{$driver}.table", config('cache.stores.database.table', 'cache'));

            $store->getConnection()
                ->table($table)
                ->whereRaw("`key` LIKE ? ESCAPE '!'", [$escaped])
                ->delete();
        }
    }

    private static function track(Company $company, string $key, DateTimeInterface|int $ttl): void
    {
        $update = static function () use ($company, $key, $ttl): void {
            $indexKey = self::indexKey($company);
            $stored = Cache::get($indexKey);
            $keys = is_array($stored)
                ? array_values(array_filter($stored, static fn (mixed $item): bool => is_string($item) && $item !== ''))
                : [];

            if (in_array($key, $keys, true)) {
                return;
            }

            $keys[] = $key;

            if (count($keys) > self::MAX_TRACKED_KEYS) {
                $evicted = array_slice($keys, 0, count($keys) - self::MAX_TRACKED_KEYS);
                $keys = array_slice($keys, -self::MAX_TRACKED_KEYS);

                foreach ($evicted as $oldKey) {
                    Cache::forget($oldKey);
                }
            }

            Cache::put($indexKey, $keys, self::indexExpiry($ttl));
        };

        $store = Cache::store()->getStore();

        if ($store instanceof LockProvider) {
            try {
                Cache::lock("company:{$company->getKey()}:keys:lock", 5)->block(2, $update);

                return;
            } catch (LockTimeoutException) {
                // Fall through to unlocked update rather than failing a dashboard read.
            }
        }

        $update();
    }

    private static function indexExpiry(DateTimeInterface|int $ttl): CarbonImmutable
    {
        $minimum = CarbonImmutable::now()->addHours(24);
        $entryExpiry = $ttl instanceof DateTimeInterface
            ? CarbonImmutable::instance($ttl)
            : CarbonImmutable::now()->addSeconds(max(0, $ttl));

        return $entryExpiry->greaterThan($minimum) ? $entryExpiry : $minimum;
    }

    private static function indexKey(Company $company): string
    {
        return "company:{$company->getKey()}:keys";
    }
}
