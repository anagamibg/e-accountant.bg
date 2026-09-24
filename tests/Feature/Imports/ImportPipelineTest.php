<?php

namespace Tests\Feature\Imports;

use App\Enums\CompanyRole;
use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Jobs\ParseImportJob;
use App\Models\Account;
use App\Models\Company;
use App\Models\Import;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Notifications\ImportFailed;
use App\Notifications\NewDataAvailable;
use App\Services\ImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\ReportFixture;
use Tests\TestCase;

/**
 * Upload, review, publish — and what happens when the same period is
 * uploaded twice.
 */
class ImportPipelineTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $accountant;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        $this->company = Company::factory()->create([
            'name' => ReportFixture::COMPANY,
            'eik' => ReportFixture::EIK,
        ]);

        $this->accountant = User::factory()->accountant()->create();
        $this->client = User::factory()->client()->create();

        $this->company->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);
        $this->company->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);
    }

    #[Test]
    public function an_upload_is_parsed_and_awaits_confirmation(): void
    {
        $import = $this->upload(ReportFixture::trialBalance());

        $this->assertSame(ImportStatus::Parsed, $import->status);
        $this->assertSame(ReportType::TrialBalance, $import->report_type);
        $this->assertSame(6, $import->row_count);
        $this->assertSame(ReportFixture::EIK, $import->detected_eik);
        $this->assertFalse($import->summary['blocking']);
    }

    #[Test]
    public function the_checks_block_a_file_belonging_to_another_company(): void
    {
        $other = Company::factory()->create(['eik' => '111222333']);
        $other->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $import = $this->upload(ReportFixture::trialBalance(), $other);

        $this->assertTrue($import->summary['blocking']);

        $eikCheck = collect($import->summary['checks'])->firstWhere('key', 'eik');
        $this->assertSame('blocking', $eikCheck['level']);
    }

    #[Test]
    public function publishing_makes_the_data_visible_and_bumps_the_data_version(): void
    {
        $version = $this->company->data_version;
        $import = $this->confirm($this->upload(ReportFixture::trialBalance()));

        $this->assertSame(ImportStatus::Imported, $import->status);
        $this->assertNotNull($import->imported_at);
        $this->assertSame($version + 1, $this->company->fresh()->data_version);
    }

    #[Test]
    public function publishing_records_the_accounts_it_saw(): void
    {
        $this->confirm($this->upload(ReportFixture::trialBalance()));

        $accounts = Account::query()
            ->where('company_id', $this->company->id)
            ->pluck('name', 'code');

        $this->assertSame('Доставчици', $accounts['401']);
        $this->assertSame(4, (int) Account::query()->firstWhere('code', '401')->class);
    }

    #[Test]
    public function a_newer_snapshot_for_the_same_period_replaces_the_previous_one(): void
    {
        $first = $this->confirm($this->upload(ReportFixture::trialBalance()));
        $second = $this->confirm($this->upload(ReportFixture::trialBalance()));

        $this->assertSame(ImportStatus::Superseded, $first->fresh()->status);
        $this->assertSame($second->id, $first->fresh()->superseded_by_id);
        $this->assertSame(ImportStatus::Imported, $second->fresh()->status);
    }

    #[Test]
    public function a_newer_ledger_retires_the_rows_it_covers(): void
    {
        $first = $this->confirm($this->upload(ReportFixture::ledger()));
        $this->assertSame(8, LedgerEntry::query()->whereNull('superseded_by_import_id')->count());

        $second = $this->confirm($this->upload(ReportFixture::ledger()));

        $this->assertSame(
            8,
            LedgerEntry::query()->whereNull('superseded_by_import_id')->count(),
            'Only the newest ledger rows should count towards the figures.',
        );

        $this->assertSame(
            8,
            LedgerEntry::query()->where('superseded_by_import_id', $second->id)->count(),
        );

        $this->assertSame(ImportStatus::Superseded, $first->fresh()->status);
    }

    #[Test]
    public function deleting_the_newest_import_restores_its_predecessor(): void
    {
        $first = $this->confirm($this->upload(ReportFixture::trialBalance()));
        $second = $this->confirm($this->upload(ReportFixture::trialBalance()));

        app(ImportService::class)->delete($second->fresh());

        $this->assertSame(ImportStatus::Imported, $first->fresh()->status);
        $this->assertNull($first->fresh()->superseded_by_id);
        $this->assertNull($second->fresh());
    }

    #[Test]
    public function deleting_from_the_preview_screen_returns_to_the_company(): void
    {
        // The preview screen is the import. Sending the accountant "back" to
        // it after deleting would land on a page that no longer exists.
        $import = $this->upload(ReportFixture::trialBalance());

        $this->actingAs($this->accountant)
            ->from(route('accountant.imports.show', $import))
            ->delete(route('accountant.imports.destroy', $import))
            ->assertRedirect(route('accountant.companies.show', $this->company));

        $this->assertNull($import->fresh());
    }

    #[Test]
    public function deleting_from_a_list_returns_to_that_list(): void
    {
        $import = $this->confirm($this->upload(ReportFixture::trialBalance()));
        $list = route('superadmin.imports.index');

        $this->actingAs(User::factory()->superadmin()->create())
            ->from($list)
            ->delete(route('superadmin.imports.destroy', $import))
            ->assertRedirect($list);
    }

    #[Test]
    public function publishing_through_the_interface_notifies_the_client(): void
    {
        Notification::fake();

        $import = $this->upload(ReportFixture::trialBalance());

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.confirm', $import), ['notify' => true])
            ->assertRedirect(route('accountant.companies.show', $this->company));

        Notification::assertSentTo($this->client, NewDataAvailable::class);
        Notification::assertNotSentTo($this->accountant, NewDataAvailable::class);
    }

    #[Test]
    public function publishing_can_be_done_without_notifying_anyone(): void
    {
        Notification::fake();

        $import = $this->upload(ReportFixture::trialBalance());

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.confirm', $import), ['notify' => false]);

        Notification::assertNothingSent();
    }

    #[Test]
    public function a_blocked_import_cannot_be_published(): void
    {
        $other = Company::factory()->create(['eik' => '111222333']);
        $other->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $import = $this->upload(ReportFixture::trialBalance(), $other);

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.confirm', $import))
            ->assertSessionHas('error');

        $this->assertSame(ImportStatus::Parsed, $import->fresh()->status);
    }

    #[Test]
    public function a_file_that_cannot_be_read_tells_the_accountant(): void
    {
        Notification::fake();

        $path = tempnam(sys_get_temp_dir(), 'broken').'.csv';
        file_put_contents($path, "not a report at all\n");

        try {
            $this->upload($path);
            $this->fail('An unrecognised file should not be accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('imports.errors.unrecognised'), $exception->getMessage());
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function re_parsing_does_not_duplicate_rows(): void
    {
        $import = $this->upload(ReportFixture::ledger());
        $this->assertSame(8, LedgerEntry::query()->where('import_id', $import->id)->count());

        app(ImportService::class)->parse($import);

        $this->assertSame(8, LedgerEntry::query()->where('import_id', $import->id)->count());
    }

    /**
     * A parse killed for memory or for time never reaches ImportService's own
     * catch. Without the job's failed() handler the row keeps the status it
     * was given on the way in, and the preview screen polls forever a file
     * that nothing is working on any more.
     */
    #[Test]
    public function a_parse_the_worker_could_not_finish_leaves_the_import_failed(): void
    {
        Notification::fake();

        $import = $this->upload(ReportFixture::trialBalance());
        $import->update(['status' => ImportStatus::Parsing]);

        (new ParseImportJob($import->getKey()))->failed(new RuntimeException('Allowed memory size exhausted'));

        $this->assertSame(ImportStatus::Failed, $import->fresh()->status);
        $this->assertSame(__('imports.parse_gave_up'), $import->fresh()->error_message);

        Notification::assertSentTo($this->accountant, ImportFailed::class);
    }

    /** A job that died after the parse already finished leaves it alone. */
    #[Test]
    public function a_finished_parse_is_not_marked_failed_afterwards(): void
    {
        $import = $this->confirm($this->upload(ReportFixture::trialBalance()));

        (new ParseImportJob($import->getKey()))->failed(new RuntimeException('too late'));

        $this->assertSame(ImportStatus::Imported, $import->fresh()->status);
    }

    private function upload(string $path, ?Company $company = null): Import
    {
        $company ??= $this->company;

        $service = app(ImportService::class);
        $file = new UploadedFile($path, basename($path), null, null, true);

        $import = $service->store($company, $this->accountant, $file, 2026, 6);

        return $service->parse($import);
    }

    private function confirm(Import $import): Import
    {
        return app(ImportService::class)->confirm($import);
    }
}
