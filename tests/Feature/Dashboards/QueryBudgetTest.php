<?php

namespace Tests\Feature\Dashboards;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Services\ImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReportFixture;
use Tests\TestCase;

/**
 * What a screen is allowed to ask the database.
 *
 * Model::shouldBeStrict() catches a relation loaded row by row, but it cannot
 * see a service called inside a loop — which is how the staff company list
 * grew a query per company and the dashboard asked which import covers June
 * once per chart that drew it. These count the questions instead.
 */
class QueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        $this->superadmin = User::factory()->superadmin()->create();
    }

    /**
     * The landing screen of every staff member. Two of these queries used to
     * be per company, so an accountant looking after two hundred of them
     * waited for four hundred round-trips before the page began.
     */
    #[Test]
    public function the_company_list_costs_the_same_whatever_it_lists(): void
    {
        Company::factory()->count(3)->create();

        // Once to warm the settings cache, which is a first-request cost and
        // not a per-company one.
        $this->queriesFor(route('superadmin.companies.index'));

        $few = $this->queriesFor(route('superadmin.companies.index'));

        Company::factory()->count(12)->create();
        $many = $this->queriesFor(route('superadmin.companies.index'));

        $this->assertSame(
            $few,
            $many,
            "3 companies cost {$few} queries and 15 cost {$many}: something is asking per row.",
        );
    }

    /**
     * A year's overview walks the months several times over — the headline
     * figures, the comparison table, the cash flow — and each pass used to
     * ask which import covers each month all over again.
     */
    #[Test]
    public function the_overview_asks_which_import_covers_a_month_once_per_month(): void
    {
        $company = Company::factory()->create([
            'name' => ReportFixture::COMPANY,
            'eik' => ReportFixture::EIK,
        ]);

        $accountant = User::factory()->accountant()->create();
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $service = app(ImportService::class);

        foreach ([ReportFixture::trialBalance(), ReportFixture::ledger()] as $path) {
            $file = new UploadedFile($path, basename($path), null, null, true);
            $import = $service->store($company, $accountant, $file, 2026, 6);
            $service->parse($import);
            $service->confirm($import->refresh());
        }

        $statements = $this->statementsFor(route('superadmin.overview', $company), $this->superadmin);

        $snapshotLookups = collect($statements)
            ->filter(fn (string $sql): bool => str_contains($sql, 'from `imports`')
                && str_contains($sql, '`period_to`'))
            ->all();

        // Twelve months of a year, plus the period on screen and the one it
        // is compared against, each asked at most twice: once for a snapshot
        // covering the period exactly and once for one ending on its last
        // day. Anything much above that is the same question being re-asked.
        $this->assertLessThanOrEqual(
            30,
            count($snapshotLookups),
            'The overview is asking which import covers a month more than once per month.',
        );

        // The rows carry a summary JSON of a few kilobytes that none of this
        // reads, so the lookups name their columns.
        foreach ($snapshotLookups as $sql) {
            $this->assertStringNotContainsString('select * from `imports`', $sql);
            $this->assertStringNotContainsString('date(`period_to`)', $sql, 'A cast keeps the column off its index.');
        }
    }

    /**
     * The ledger screen used to resolve which imports are live twice, ask
     * the company's whole ledger for its distinct document types on every
     * page view, and read the chart of accounts twice over.
     */
    #[Test]
    public function the_ledger_screen_does_not_ask_the_same_question_twice(): void
    {
        [$company, $accountant] = $this->companyWithFigures();

        // The first view works the document types out and keeps them under
        // the company's data version; a publish is what changes them.
        $first = $this->statementsFor(route('accountant.ledger', $company), $accountant);
        $this->assertSame(1, $this->countMatching($first, 'distinct'));

        $statements = $this->statementsFor(route('accountant.ledger', $company), $accountant);

        $this->assertSame(
            0,
            $this->countMatching($statements, 'distinct'),
            'The document-type list is worked out on every page view rather than cached.',
        );

        $this->assertLessThanOrEqual(
            1,
            $this->countMatching($statements, 'from `accounts`'),
            'The chart of accounts is being read more than once.',
        );
    }

    /**
     * Both halves of the partners screen come out of one report. It used to
     * be loaded whole for customers and then whole again for suppliers, with
     * every other account's rows coming along for the journey.
     */
    #[Test]
    public function the_partners_screen_reads_the_analytic_balance_once(): void
    {
        [$company, $accountant] = $this->companyWithFigures();

        $statements = $this->statementsFor(route('accountant.partners', $company), $accountant);

        $analytic = collect($statements)
            ->filter(fn (string $sql): bool => str_contains($sql, 'from `analytical_balance_lines`'))
            ->values();

        $this->assertCount(1, $analytic, 'The analytic balance is read more than once.');
        $this->assertStringContainsString('account_code` like', $analytic->first());
    }

    /**
     * @return array{0: Company, 1: User}
     */
    private function companyWithFigures(): array
    {
        $company = Company::factory()->create([
            'name' => ReportFixture::COMPANY,
            'eik' => ReportFixture::EIK,
        ]);

        $accountant = User::factory()->accountant()->create();
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $service = app(ImportService::class);

        foreach ([ReportFixture::trialBalance(), ReportFixture::analyticalBalance(), ReportFixture::ledger()] as $path) {
            $file = new UploadedFile($path, basename($path), null, null, true);
            $import = $service->store($company, $accountant, $file, 2026, 6);
            $service->parse($import);
            $service->confirm($import->refresh());
        }

        return [$company, $accountant];
    }

    /**
     * @param  array<int, string>  $statements
     */
    private function countMatching(array $statements, string $needle): int
    {
        return count(array_filter($statements, fn (string $sql): bool => str_contains($sql, $needle)));
    }

    private function queriesFor(string $url): int
    {
        return count($this->statementsFor($url, $this->superadmin));
    }

    /**
     * @return array<int, string>
     */
    private function statementsFor(string $url, User $as): array
    {
        $statements = [];

        DB::flushQueryLog();
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->actingAs($as)->get($url)->assertOk();

        return $statements;
    }
}
