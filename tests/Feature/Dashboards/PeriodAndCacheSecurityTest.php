<?php

namespace Tests\Feature\Dashboards;

use App\Enums\CompanyRole;
use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Models\Company;
use App\Models\DashboardLayout;
use App\Models\Import;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Support\DashboardModules;
use App\Support\Period;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Security and DoS-resistance invariants for PeriodResolver and DashboardMetrics:
 * bounded calendar years and custom date spans, zero unbounded cache file growth
 * for custom periods, and protection/throttling around X-Customising and custom queries.
 */
class PeriodAndCacheSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $client;

    private ?string $isolatedCachePath = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->client = User::factory()->client()->create();

        $this->company->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->isolatedCachePath !== null && is_dir($this->isolatedCachePath)) {
            File::deleteDirectory($this->isolatedCachePath);
        }

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // 3. PeriodResolver unbounded span & year bounds
    // -------------------------------------------------------------------------

    #[Test]
    public function period_resolver_rejects_unbounded_custom_spans_and_prevents_query_amplification(): void
    {
        $importQueries = 0;

        DB::listen(function ($query) use (&$importQueries): void {
            if (str_contains($query->sql, 'from `imports`')) {
                $importQueries++;
            }
        });

        // An extreme 9,000-year span would enumerate 108,000 months (~216,000 imports queries)
        // if unbounded; it must fall back immediately in O(1).
        $response = $this->actingAs($this->client)->get(
            route('client.overview', [
                $this->company,
                'period' => 'custom',
                'from' => '1000-01-01',
                'to' => '9999-12-31',
            ]),
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('period.type', 'month')
            ->etc());

        $this->assertLessThanOrEqual(
            40,
            $importQueries,
            "Unbounded custom span amplified into {$importQueries} imports queries.",
        );

        // Even within allowed years (2000..now), a span exceeding max_custom_months (60) must fall back.
        $this->actingAs($this->client)
            ->get(route('client.overview', [
                $this->company,
                'period' => 'custom',
                'from' => '2018-01-01',
                'to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('period.type', 'month')
                ->etc());

        // Relative Carbon strings and invalid calendar dates must also fall back.
        $this->actingAs($this->client)
            ->get(route('client.overview', [
                $this->company,
                'period' => 'custom',
                'from' => '2026-02-31',
                'to' => '2026-06-30',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('period.type', 'month')
                ->etc());

        // A valid bounded custom span still works cleanly.
        $this->actingAs($this->client)
            ->get(route('client.overview', [
                $this->company,
                'period' => 'custom',
                'from' => '2026-01-01',
                'to' => '2026-06-30',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('period.type', 'custom')
                ->where('period.from', '2026-01-01')
                ->where('period.to', '2026-06-30')
                ->etc());
    }

    #[Test]
    public function period_resolver_clamps_out_of_bounds_years_for_standard_periods(): void
    {
        $maxYear = Period::latestSelectableYear();

        foreach ([
            ['period' => 'year', 'year' => 9999],
            ['period' => 'month', 'year' => 1800, 'month' => 6],
            ['period' => 'month', 'year' => -5, 'month' => 6],
            ['period' => 'month', 'year' => 'not-a-year', 'month' => 6],
            ['period' => 'quarter', 'year' => $maxYear + 10, 'quarter' => 2],
        ] as $query) {
            $response = $this->actingAs($this->client)
                ->get(route('client.overview', [$this->company, ...$query]))
                ->assertOk();

            $period = $response->viewData('page')['props']['period'];
            $resolvedYear = (int) substr((string) $period['from'], 0, 4);

            $this->assertGreaterThanOrEqual(
                2000,
                $resolvedYear,
                'Resolved year must never fall below the allowed minimum.',
            );
            $this->assertLessThanOrEqual(
                $maxYear,
                $resolvedYear,
                'Resolved year must never exceed the current selectable year.',
            );
        }
    }

    // -------------------------------------------------------------------------
    // 4. DashboardMetrics cache cardinality & X-Customising protection
    // -------------------------------------------------------------------------

    #[Test]
    public function arbitrary_custom_periods_do_not_create_files_in_file_cache_store(): void
    {
        $this->isolatedCachePath = storage_path('framework/testing/cache-cardinality-'.uniqid('', true));
        File::ensureDirectoryExists($this->isolatedCachePath);

        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => $this->isolatedCachePath,
            'cache.stores.file.lock_path' => $this->isolatedCachePath,
        ]);
        Cache::forgetDriver('file');
        Cache::setDefaultDriver('file');

        // First request warms any fixed shared entries (e.g. settings and the
        // single bounded yearly entry for 2026 used by monthComparison).
        $this->actingAs($this->client)
            ->get(route('client.overview', [
                $this->company,
                'period' => 'custom',
                'from' => '2026-01-01',
                'to' => '2026-01-01',
            ]))
            ->assertOk();

        $filesAfterFirst = $this->countFilesIn($this->isolatedCachePath);

        // Ten distinct custom date pairs must NOT write new files to FileStore.
        for ($day = 2; $day <= 11; $day++) {
            $to = sprintf('2026-01-%02d', $day);

            $this->actingAs($this->client)
                ->get(route('client.overview', [
                    $this->company,
                    'period' => 'custom',
                    'from' => '2026-01-01',
                    'to' => $to,
                ]))
                ->assertOk();

            $this->assertFalse(
                Cache::store('file')->has($this->company->cacheKey($this->client->locale.':summary:20260101-202601'.sprintf('%02d', $day))),
                'Custom period metrics must not be persisted into the file cache.',
            );
        }

        $filesAfterBatch = $this->countFilesIn($this->isolatedCachePath);

        $this->assertSame(
            $filesAfterFirst,
            $filesAfterBatch,
            'Rotating custom date ranges must not grow the number of files in FileStore.',
        );

        // Standard periods remain cached as expected.
        $this->actingAs($this->client)
            ->get(route('client.overview', [
                $this->company,
                'period' => 'month',
                'year' => 2026,
                'month' => 6,
            ]))
            ->assertOk();

        $this->assertTrue(
            Cache::store('file')->has($this->company->cacheKey($this->client->locale.':summary:20260601-20260630')),
            'Standard month periods must still be cached.',
        );
    }

    #[Test]
    public function x_customising_header_is_throttled_and_requires_valid_value(): void
    {
        DashboardLayout::query()->create([
            'user_id' => $this->client->getKey(),
            'company_id' => $this->company->getKey(),
            'modules' => array_map(
                static fn (array $entry): array => [...$entry, 'visible' => $entry['key'] === 'revenue'],
                DashboardModules::defaults(),
            ),
        ]);

        // Bogus header values must not trigger full hidden-module computation.
        $this->actingAs($this->client)
            ->withHeader('X-Customising', '0')
            ->get(route('client.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('summary')
                ->missing('monthly')
                ->missing('cashFlow')
                ->etc());

        // Repeated X-Customising requests are throttled (10/min total with the header).
        for ($attempt = 1; $attempt <= 9; $attempt++) {
            $this->actingAs($this->client)
                ->withHeader('X-Customising', '1')
                ->get(route('client.overview', $this->company))
                ->assertOk();
        }

        $this->actingAs($this->client)
            ->withHeader('X-Customising', '1')
            ->get(route('client.overview', $this->company))
            ->assertStatus(429);
    }

    #[Test]
    public function repeated_custom_period_requests_are_throttled(): void
    {
        for ($day = 1; $day <= 15; $day++) {
            $this->actingAs($this->client)
                ->get(route('client.overview', [
                    $this->company,
                    'period' => 'custom',
                    'from' => '2026-01-01',
                    'to' => sprintf('2026-01-%02d', $day),
                ]))
                ->assertOk();
        }

        $this->actingAs($this->client)
            ->get(route('client.overview', [
                $this->company,
                'period' => 'custom',
                'from' => '2026-01-01',
                'to' => '2026-01-16',
            ]))
            ->assertStatus(429);
    }

    #[Test]
    public function period_resolver_and_ledger_filters_handle_array_query_params_and_escape_like_wildcards(): void
    {
        $import = Import::factory()->create([
            'company_id' => $this->company->getKey(),
            'report_type' => ReportType::Ledger,
            'status' => ImportStatus::Imported,
            'period_year' => 2026,
            'period_month' => 6,
            'period_from' => '2026-06-01',
            'period_to' => '2026-06-30',
            'imported_at' => now(),
        ]);

        LedgerEntry::query()->create([
            'import_id' => $import->getKey(),
            'company_id' => $this->company->getKey(),
            'account_code' => '601',
            'entry_date' => '2026-06-10',
            'doc_type' => 'INV',
            'doc_number' => '100',
            'comment' => '50% discount applied',
            'debit' => 50,
            'credit' => 0,
            'running_balance' => 50,
            'row_no' => 1,
        ]);

        LedgerEntry::query()->create([
            'import_id' => $import->getKey(),
            'company_id' => $this->company->getKey(),
            'account_code' => '602',
            'entry_date' => '2026-06-11',
            'doc_type' => 'INV',
            'doc_number' => '101',
            'comment' => 'Regular office_supplies purchase',
            'debit' => 100,
            'credit' => 0,
            'running_balance' => 150,
            'row_no' => 2,
        ]);

        // Array-typed query parameters must not trigger Array-to-string conversion errors.
        $this->actingAs($this->client)
            ->get(route('client.overview', $this->company).'?period[]=month')
            ->assertOk();

        $this->actingAs($this->client)
            ->get(route('client.ledger', $this->company).'?period[]=month&account[]=601&doc_type[]=INV&search[]=test')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.account', null)
                ->where('filters.doc_type', null)
                ->where('filters.search', null)
                ->where('totals.rows', 2)
                ->etc());

        // LIKE wildcards (% and _) must be matched literally rather than matching every row.
        $this->actingAs($this->client)
            ->get(route('client.ledger', [$this->company, 'search' => '%']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('totals.rows', 1)->etc());

        $this->actingAs($this->client)
            ->get(route('client.ledger', [$this->company, 'search' => '_']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('totals.rows', 1)->etc());

        $this->actingAs($this->client)
            ->get(route('client.ledger', [$this->company, 'account' => '60_']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('totals.rows', 0)->etc());
    }

    private function countFilesIn(string $directory): int
    {
        return iterator_count(Finder::create()->files()->in($directory));
    }
}
