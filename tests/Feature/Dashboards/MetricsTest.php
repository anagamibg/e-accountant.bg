<?php

namespace Tests\Feature\Dashboards;

use App\Enums\CompanyRole;
use App\Enums\ReportType;
use App\Models\Company;
use App\Models\User;
use App\Services\ActiveDataQuery;
use App\Services\DashboardMetrics;
use App\Services\ImportService;
use App\Support\Period;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReportFixture;
use Tests\TestCase;

/**
 * The figures a client reads off the dashboard.
 *
 * The fixtures describe four known transactions, so every number here can be
 * checked by hand against the story in ReportFixture.
 */
class MetricsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $accountant;

    private Period $halfYear;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        $this->company = Company::factory()->create([
            'name' => ReportFixture::COMPANY,
            'eik' => ReportFixture::EIK,
        ]);

        $this->accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $this->halfYear = new Period(
            now()->parse('2026-01-01')->toImmutable(),
            now()->parse('2026-06-30')->toImmutable(),
            'ytd',
        );
    }

    #[Test]
    public function revenue_minus_expenses_equals_the_reported_result(): void
    {
        $this->publishAll();

        $flows = $this->metrics()->flows($this->company, $this->halfYear);

        $this->assertSame(5000.0, $flows['revenue']);
        $this->assertSame(1000.0, $flows['expenses']);
        $this->assertSame(4000.0, $flows['profit']);
        $this->assertSame(
            round($flows['revenue'] - $flows['expenses'], 2),
            $flows['profit'],
        );
    }

    #[Test]
    public function monthly_figures_follow_the_dates_on_the_postings(): void
    {
        $this->publishAll();

        $monthly = collect($this->metrics()->monthlyFlows($this->company, $this->halfYear))
            ->keyBy('month');

        $this->assertSame(5000.0, $monthly['2026-01']['revenue']);
        $this->assertSame(0.0, $monthly['2026-02']['revenue']);
        $this->assertSame(1000.0, $monthly['2026-03']['expenses']);
        $this->assertSame(4000.0, $monthly['2026-06']['cumulative_profit']);
    }

    #[Test]
    public function closing_balances_come_from_the_trial_balance_snapshot(): void
    {
        $this->publishAll();

        $balances = $this->metrics()->balances($this->company, $this->halfYear);

        $this->assertSame(4500.0, $balances['cash']);
        $this->assertSame(1000.0, $balances['receivables']);
        $this->assertSame(200.0, $balances['payables']);
    }

    #[Test]
    public function cash_movements_are_split_into_money_in_and_money_out(): void
    {
        $this->publishAll();

        $cash = collect($this->metrics()->monthlyCashFlow($this->company, $this->halfYear))
            ->keyBy('month');

        $this->assertSame(4500.0, $cash['2026-02']['inflow']);
        $this->assertSame(800.0, $cash['2026-04']['outflow']);
        $this->assertSame(-800.0, $cash['2026-04']['net']);
    }

    #[Test]
    public function revenue_is_attributed_to_the_customer_on_the_posting(): void
    {
        $this->publishAll();

        $customers = $this->metrics()->revenueByCustomer($this->company, $this->halfYear);

        $this->assertSame('Голям Клиент АД', $customers[0]['label']);
        $this->assertSame(5000.0, $customers[0]['amount']);
    }

    #[Test]
    public function the_breakdown_by_element_works_from_the_ledger_alone(): void
    {
        // No trial balance, so the turnovers are added up from the postings
        // rather than read off a snapshot. The split has to hold either way.
        $this->publish(ReportFixture::ledger());

        $this->assertSame(
            [['label' => 'Външни услуги', 'account_code' => '602', 'amount' => 1000.0]],
            $this->metrics()->expenseElements($this->company, $this->halfYear),
        );

        $this->assertSame(
            [['label' => 'Услуги', 'account_code' => '703', 'amount' => 5000.0]],
            $this->metrics()->revenueElements($this->company, $this->halfYear),
        );
    }

    #[Test]
    public function closing_entries_are_left_out_of_revenue(): void
    {
        $this->publishAll();

        // Book the revenue away to retained earnings, as a year-end close does.
        $this->company->ledgerEntries()->create([
            'import_id' => $this->company->imports()->ofType(ReportType::Ledger)->first()->id,
            'account_code' => '703',
            'entry_date' => '2026-06-30',
            'doc_type' => 'МО',
            'contra_account_code' => '123',
            'debit' => 5000,
            'credit' => 0,
        ]);

        $this->company->bumpDataVersion();

        $this->assertSame(
            5000.0,
            $this->metrics()->flows($this->company, $this->halfYear)['revenue'],
            'A close to account 12x must not erase the revenue for the period.',
        );
    }

    #[Test]
    public function the_coverage_grid_lists_every_month_the_ledger_spans(): void
    {
        $this->publishAll();

        $coverage = app(ActiveDataQuery::class)->coverage($this->company);

        $this->assertSame(
            ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'],
            $coverage->keys()->all(),
        );

        // A snapshot states balances at its end date only.
        $this->assertTrue($coverage['2026-06']['trial_balance']);
        $this->assertArrayNotHasKey('trial_balance', $coverage['2026-03']);
        $this->assertTrue($coverage['2026-03']['ledger']);
    }

    #[Test]
    public function a_snapshot_is_only_exact_for_the_month_it_ends_in(): void
    {
        $this->publishAll();

        $data = app(ActiveDataQuery::class);

        $june = $data->snapshot($this->company, ReportType::TrialBalance, 2026, 6);
        $this->assertTrue($data->snapshotIsExact($june, 2026, 6));

        $august = $data->snapshot($this->company, ReportType::TrialBalance, 2026, 8);
        $this->assertNotNull($august, 'The nearest earlier snapshot is offered as a fallback.');
        $this->assertFalse($data->snapshotIsExact($august, 2026, 8));
    }

    #[Test]
    public function figures_are_recalculated_after_a_new_upload(): void
    {
        $this->publishAll();

        $before = $this->metrics()->flows($this->company, $this->halfYear);
        $this->assertSame(5000.0, $before['revenue']);

        // Publishing again bumps the data version, so the cached aggregate
        // for the old version can never be served.
        $this->publish(ReportFixture::ledger());

        $after = $this->metrics()->flows($this->company->fresh(), $this->halfYear);
        $this->assertSame(5000.0, $after['revenue'], 'Re-uploading the same period must not double the figures.');
    }

    private function metrics(): DashboardMetrics
    {
        return app(DashboardMetrics::class);
    }

    private function publishAll(): void
    {
        $this->publish(ReportFixture::trialBalance());
        $this->publish(ReportFixture::analyticalBalance());
        $this->publish(ReportFixture::ledger());
    }

    private function publish(string $path): void
    {
        $service = app(ImportService::class);
        $file = new UploadedFile($path, basename($path), null, null, true);

        $import = $service->store($this->company, $this->accountant, $file, 2026, 6);
        $service->parse($import);
        $service->confirm($import->refresh());
    }
}
