<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Enums\DocumentType;
use App\Enums\ImportStatus;
use App\Models\Company;
use App\Models\Document;
use App\Models\Import;
use App\Models\User;
use App\Notifications\DocumentsUploaded;
use App\Support\DashboardModules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Deactivating a company takes it out of the customer's hands completely — not
 * just out of their switcher, but off every direct URL too. Staff still open
 * it so they can inspect history or switch it back on.
 */
class InactiveCompanyAccessTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $client;

    private User $accountant;

    private User $superadmin;

    private Import $import;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        $this->company = Company::factory()->create(['is_active' => false]);
        $this->client = User::factory()->client()->create();
        $this->accountant = User::factory()->accountant()->create();
        $this->superadmin = User::factory()->superadmin()->create();

        $this->company->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);
        $this->company->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $importPath = "companies/{$this->company->id}/imports/1/report.xls";
        Storage::disk('private')->put($importPath, 'spreadsheet');
        $this->import = Import::factory()
            ->for($this->company)
            ->for($this->accountant, 'uploader')
            ->status(ImportStatus::Imported)
            ->create(['file_path' => $importPath]);

        $docPath = "companies/{$this->company->id}/documents/2026/06/invoice.pdf";
        Storage::disk('private')->put($docPath, 'pdf-bytes');
        $this->document = Document::factory()
            ->for($this->company)
            ->for($this->client, 'uploader')
            ->create(['file_path' => $docPath]);
    }

    #[Test]
    public function a_client_cannot_read_an_inactive_company_via_direct_urls(): void
    {
        $this->actingAs($this->client);

        $this->get(route('client.overview', $this->company))->assertForbidden();
        $this->get(route('client.trial-balance', $this->company))->assertForbidden();
        $this->get(route('client.ledger', $this->company))->assertForbidden();
        $this->get(route('client.partners', $this->company))->assertForbidden();
        $this->get(route('client.reports', $this->company))->assertForbidden();
        $this->get(route('client.reports.download', [$this->company, $this->import]))->assertForbidden();
        $this->get(route('client.documents', $this->company))->assertForbidden();
        $this->get(route('client.documents.download', [$this->company, $this->document]))->assertForbidden();
        $this->get(route('client.documents.archive', $this->company))->assertForbidden();
    }

    #[Test]
    public function a_client_cannot_upload_delete_or_customise_an_inactive_company(): void
    {
        $this->actingAs($this->client);

        $this->get(route('client.documents.create', $this->company))->assertForbidden();

        $this->post(route('client.documents.store', $this->company), [
            'files' => [UploadedFile::fake()->create('invoice.pdf', 10)],
            'file_count' => 1,
            'type' => DocumentType::Invoice->value,
            'year' => 2026,
            'month' => 6,
        ])->assertForbidden();

        Notification::assertNotSentTo($this->accountant, DocumentsUploaded::class);
        $this->assertSame(1, Document::query()->where('company_id', $this->company->id)->count());

        $this->delete(route('client.documents.destroy', [$this->company, $this->document]))
            ->assertForbidden();

        $this->assertDatabaseHas('documents', ['id' => $this->document->id]);

        $this->put(route('client.dashboard.update', $this->company), [
            'modules' => DashboardModules::defaults(),
        ])->assertForbidden();

        $this->delete(route('client.dashboard.destroy', $this->company))->assertForbidden();
    }

    #[Test]
    public function staff_keep_access_to_inactive_companies(): void
    {
        $this->actingAs($this->accountant)
            ->get(route('accountant.companies.show', $this->company))
            ->assertOk();

        $this->actingAs($this->accountant)
            ->get(route('accountant.overview', $this->company))
            ->assertOk();

        $this->actingAs($this->accountant)
            ->get(route('accountant.documents', $this->company))
            ->assertOk();

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.companies.show', $this->company))
            ->assertOk();

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.overview', $this->company))
            ->assertOk();
    }
}
