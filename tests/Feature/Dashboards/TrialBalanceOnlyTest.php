<?php

namespace Tests\Feature\Dashboards;

use App\Enums\CompanyRole;
use App\Enums\ImportStatus;
use App\Enums\SourceSystem;
use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use App\Services\DashboardMetrics;
use App\Services\ImportService;
use App\Support\Period;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PrintedReportFixture;
use Tests\TestCase;

/**
 * A company whose accountant only has trial balances.
 *
 * Some packages give the accountant a print-out and nothing else: no
 * chronological ledger, no spreadsheet. The dashboards have to work from that
 * alone, which they do by reading turnovers out of the snapshots — and the
 * arithmetic differs from the ledger's, because a trial balance cannot tell a
 * closing entry from a correction.
 */
class TrialBalanceOnlyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $accountant;

    /** @var array<int, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        $this->company = Company::factory()->create([
            'name' => PrintedReportFixture::COMPANY,
            'eik' => '123456789',
        ]);

        $this->accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_printed_report_can_be_uploaded_and_published(): void
    {
        $import = $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $this->assertSame(ImportStatus::Imported, $import->status);
        $this->assertSame(SourceSystem::Other, $import->source_system);
        $this->assertSame(count(PrintedReportFixture::ACCOUNTS), $import->row_count);
        $this->assertSame('EUR', $import->currency);
    }

    #[Test]
    public function the_upload_warns_that_the_company_and_the_currency_were_not_stated(): void
    {
        $import = $this->upload('01.02.2026', '28.02.2026', 2026, 2);

        $checks = collect($import->summary['checks'])->keyBy('key');

        $this->assertFalse($import->summary['blocking'], 'A print-out must not be blocked for what it cannot state.');
        $this->assertSame('warning', $checks['eik']['level']);
        $this->assertSame('warning', $checks['currency']['level']);
    }

    #[Test]
    public function the_report_totals_are_checked_against_the_parsed_rows(): void
    {
        $import = $this->upload('01.02.2026', '28.02.2026', 2026, 2);

        $checks = collect($import->summary['checks'])->keyBy('key');

        $this->assertSame('ok', $checks['balanced']['level']);
        $this->assertSame('ok', $checks['row_sum']['level']);
    }

    #[Test]
    public function the_figures_come_from_the_trial_balance_alone(): void
    {
        $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $flows = $this->metrics()->flows($this->company, Period::month(2026, 2));

        // Credit turnover of group 70 and debit turnover of group 60.
        $this->assertSame(5000.0, $flows['revenue']);
        $this->assertSame(1000.0, $flows['expenses']);
        $this->assertSame(4000.0, $flows['profit']);
    }

    #[Test]
    public function the_vat_position_reads_an_analytic_code_as_a_chart_code(): void
    {
        $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $balances = $this->metrics()->balances($this->company, Period::month(2026, 2));

        // The report prints 453/9 where the national chart says 4539. Without
        // that being understood the VAT card would read zero.
        $this->assertSame(-800.0, $balances['vat'], 'VAT payable of 800 was not recognised.');
        $this->assertSame(4500.0, $balances['cash']);
        $this->assertSame(2000.0, $balances['receivables']);
        $this->assertSame(400.0, $balances['payables']);
    }

    #[Test]
    public function the_breakdown_by_element_reads_an_analytic_code_and_names_it(): void
    {
        $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $metrics = $this->metrics();
        $period = Period::month(2026, 2);

        // The report prints 602/4; the element is 602, named for a reader who
        // does not have the chart of accounts in front of them.
        $this->assertSame(
            [['label' => 'Външни услуги', 'account_code' => '602', 'amount' => 1000.0]],
            $metrics->expenseElements($this->company, $period),
        );

        $this->assertSame(
            [['label' => 'Услуги', 'account_code' => '703', 'amount' => 5000.0]],
            $metrics->revenueElements($this->company, $period),
        );

        // What the cards say, so a reader adding up the bars arrives at them.
        $flows = $metrics->flows($this->company, $period);
        $this->assertSame($flows['expenses'], 1000.0);
        $this->assertSame($flows['revenue'], 5000.0);
    }

    #[Test]
    public function the_client_sees_the_breakdowns_on_the_overview(): void
    {
        $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $client = User::factory()->client()->create();
        $this->company->users()->attach($client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        $this->actingAs($client)
            ->get(route('client.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('expenseElements.0.label', 'Външни услуги')
                ->where('revenueElements.0.label', 'Услуги'));
    }

    #[Test]
    public function a_month_is_read_out_of_two_cumulative_reports(): void
    {
        // What the accountant actually exports: a report from the start of the
        // year to the end of each month. February's own figures are the
        // difference between the two.
        $this->publish('01.01.2026', '31.01.2026', 2026, 1);
        $this->publish('01.01.2026', '28.02.2026', 2026, 2);

        $comparison = $this->metrics()->monthComparison($this->company, Period::month(2026, 2));
        $months = collect($comparison['months'])->keyBy('month');

        $this->assertSame(5000.0, $months['2026-01']['revenue']);
        $this->assertSame(0.0, $months['2026-02']['revenue'], 'The cumulative report was not differenced.');
        $this->assertTrue($months['2026-02']['in_period']);
    }

    /**
     * One report from January to the end of February, and nothing before it.
     * February alone cannot be read out of that, and the cards used to say
     * zero — for the month, the quarter and the year alike — while the trial
     * balance screen next to them showed the whole half-year.
     */
    #[Test]
    public function a_lone_cumulative_report_is_shown_with_its_own_dates(): void
    {
        $this->publish('01.01.2026', '28.02.2026', 2026, 2);

        $metrics = $this->metrics();

        foreach ([Period::month(2026, 2), Period::quarter(2026, 1), Period::year(2026)] as $period) {
            $summary = $metrics->summary($this->company, $period);

            $this->assertSame(5000.0, $summary['revenue']['value'], "Nothing was read for {$period->key()}.");
            $this->assertSame(1000.0, $summary['expenses']['value']);
            $this->assertSame(
                ['from' => '2026-01-01', 'to' => '2026-02-28'],
                $metrics->flowsPeriod($this->company, $period),
            );

            // Two months against one would be a percentage of nothing.
            $this->assertNull($summary['revenue']['previous']);
            $this->assertNull($summary['revenue']['change']);
        }

        // The breakdowns are the same figures, split; they agree with the cards.
        $this->assertSame(1000.0, $metrics->expenseElements($this->company, Period::month(2026, 2))[0]['amount']);

        // February has an upload but no figures of its own; a zero there
        // would read as a month without business.
        $months = collect($metrics->monthComparison($this->company, Period::month(2026, 2))['months'])->keyBy('month');
        $this->assertFalse($months['2026-02']['has_data']);

        // A month the report does not reach is not answered from it.
        $this->assertNull($metrics->flowsPeriod($this->company, Period::month(2026, 1)));
        $this->assertSame(0.0, $metrics->flows($this->company, Period::month(2026, 1))['revenue']);
    }

    #[Test]
    public function an_exact_report_carries_no_note_about_its_dates(): void
    {
        $this->publish('01.01.2026', '31.01.2026', 2026, 1);
        $this->publish('01.01.2026', '28.02.2026', 2026, 2);

        $this->assertNull($this->metrics()->flowsPeriod($this->company, Period::month(2026, 2)));
        $this->assertNull($this->metrics()->flowsPeriod($this->company, Period::yearToDate(2026, 2)));

        $months = collect($this->metrics()->monthComparison($this->company, Period::month(2026, 2))['months'])->keyBy('month');
        $this->assertTrue($months['2026-02']['has_data']);
    }

    #[Test]
    public function a_month_without_a_report_shows_the_last_balances_there_are(): void
    {
        $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $metrics = $this->metrics();

        // What the banner says: no report for April, balances as of February.
        $this->assertSame(
            $metrics->balances($this->company, Period::month(2026, 2)),
            $metrics->balances($this->company, Period::month(2026, 4)),
        );
        $this->assertSame(4500.0, $metrics->balances($this->company, Period::year(2026))['cash']);
    }

    #[Test]
    public function euro_is_not_compared_with_leva(): void
    {
        // A print-out states no currency; the changeover decides it.
        $this->publish('01.12.2025', '31.12.2025', 2025, 12);
        $this->publish('01.01.2026', '31.01.2026', 2026, 1);

        $summary = $this->metrics()->summary($this->company, Period::month(2026, 1));

        $this->assertSame(5000.0, $summary['revenue']['value']);
        $this->assertNull($summary['revenue']['previous']);
        $this->assertNull($summary['revenue']['change']);
    }

    #[Test]
    public function the_overview_tells_the_reader_which_dates_the_figures_cover(): void
    {
        $this->publish('01.01.2026', '28.02.2026', 2026, 2);

        $client = User::factory()->client()->create();
        $this->company->users()->attach($client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        $this->actingAs($client)
            ->get(route('client.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('period.type', 'month')
                ->where('summary.revenue.value', 5000)
                ->where('context.flows_period.from', '2026-01-01')
                ->where('context.flows_period.to', '2026-02-28'));
    }

    #[Test]
    public function the_comparison_covers_the_whole_year_and_marks_the_months_without_data(): void
    {
        $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $comparison = $this->metrics()->monthComparison($this->company, Period::month(2026, 2));
        $months = collect($comparison['months'])->keyBy('month');

        $this->assertSame(2026, $comparison['year']);
        $this->assertCount(12, $comparison['months']);
        $this->assertTrue($months['2026-02']['has_data']);
        $this->assertFalse($months['2026-05']['has_data']);
        $this->assertSame(5000.0, $comparison['totals']['revenue']);
    }

    #[Test]
    public function the_client_sees_the_comparison_on_the_overview(): void
    {
        $this->publish('01.02.2026', '28.02.2026', 2026, 2);

        $client = User::factory()->client()->create();
        $this->company->users()->attach($client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        $this->actingAs($client)
            ->get(route('client.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('monthComparison.year', 2026)
                ->has('monthComparison.months', 12));
    }

    private function metrics(): DashboardMetrics
    {
        return app(DashboardMetrics::class);
    }

    private function upload(string $from, string $to, int $year, int $month): Import
    {
        $path = PrintedReportFixture::trialBalance($from, $to);
        $this->files[] = $path;

        $service = app(ImportService::class);
        $import = $service->store(
            $this->company,
            $this->accountant,
            new UploadedFile($path, basename($path), null, null, true),
            $year,
            $month,
        );

        return $service->parse($import);
    }

    private function publish(string $from, string $to, int $year, int $month): Import
    {
        return app(ImportService::class)->confirm($this->upload($from, $to, $year, $month));
    }
}
