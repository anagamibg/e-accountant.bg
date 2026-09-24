<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Enums\DocumentType;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Reading a company without leaving the area you are working in.
 *
 * The figures, the paperwork and the reports are the same screens for
 * everyone, but the address they are read at is not: an accountant who clicks
 * "documents" and lands in /client has been handed the customer's own view of
 * the portal without asking for it. Going there is a step of its own, and the
 * banner waiting there offers the way back.
 */
class CompanyWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $accountant;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        $this->company = Company::factory()->create();
        $this->accountant = User::factory()->accountant()->create();
        $this->client = User::factory()->client()->create();

        $this->company->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);
        $this->company->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    public static function companyScreens(): array
    {
        return [
            'the overview' => ['overview', 'client/overview'],
            'the trial balance' => ['trial-balance', 'client/trial-balance'],
            'the ledger' => ['ledger', 'client/ledger'],
            'the partners' => ['partners', 'client/partners'],
            'the reports' => ['reports', 'client/reports'],
            'the documents' => ['documents', 'client/documents'],
        ];
    }

    #[Test]
    #[DataProvider('companyScreens')]
    public function an_accountant_reads_a_company_screen_in_their_own_area(
        string $screen,
        string $component,
    ): void {
        $this->actingAs($this->accountant)
            ->get(route("accountant.{$screen}", $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component($component));
    }

    #[Test]
    #[DataProvider('companyScreens')]
    public function a_superadmin_reads_the_same_screen_in_theirs(
        string $screen,
        string $component,
    ): void {
        $this->actingAs(User::factory()->superadmin()->create())
            ->get(route("superadmin.{$screen}", $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component($component));
    }

    /** Every link the folder hands out stays where the reader already is. */
    #[Test]
    public function the_document_folder_links_into_the_area_it_was_opened_from(): void
    {
        $this->file();

        $this->actingAs($this->accountant)
            ->get(route('accountant.documents', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('links.upload', route('accountant.documents.create', $this->company))
                ->where('links.root', route('accountant.documents', $this->company))
                ->where('links.archive', route('accountant.documents.archive', $this->company))
                ->where('folders.0.url', route('accountant.documents', [
                    $this->company, 'year' => 2026,
                ]))
            );
    }

    #[Test]
    public function the_customer_keeps_their_own_addresses(): void
    {
        $this->file();

        $this->actingAs($this->client)
            ->get(route('client.documents', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('links.upload', route('client.documents.create', $this->company))
                ->where('folders.0.url', route('client.documents', [
                    $this->company, 'year' => 2026,
                ]))
            );
    }

    /**
     * Filing from the accountant's area comes back to the accountant's area.
     * Being bounced into /client by pressing "upload" is the whole complaint.
     */
    #[Test]
    public function filing_a_document_comes_back_to_the_area_it_was_filed_from(): void
    {
        $this->actingAs($this->accountant)
            ->post(route('accountant.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('фактура.pdf', 10)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertRedirect(route('accountant.documents', [
                $this->company, 'year' => 2026, 'month' => 6,
            ]));
    }

    #[Test]
    public function a_document_is_downloaded_and_deleted_without_changing_areas(): void
    {
        $document = $this->file();

        $this->actingAs($this->accountant)
            ->get(route('accountant.documents.download', [$this->company, $document]))
            ->assertOk();

        // The month loses its last document, so the folder goes with it and
        // the reader is moved up — still in their own area.
        $this->actingAs($this->accountant)
            ->delete(route('accountant.documents.destroy', [$this->company, $document]))
            ->assertRedirect(route('accountant.documents', $this->company));
    }

    /** The company page sends the reader to the paperwork, not out of the area. */
    #[Test]
    public function the_company_page_opens_the_paperwork_in_its_own_area(): void
    {
        $this->actingAs($this->accountant)
            ->get(route('accountant.companies.show', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('links.documents', route('accountant.documents', $this->company))
                // The one link that does leave, and it is the button that
                // says so.
                ->where('links.client_view', route('client.overview', $this->company))
            );
    }

    /**
     * An arrangement of the overview belongs to the person whose overview it
     * is, so staff are handed nowhere to save one.
     */
    #[Test]
    public function staff_are_offered_no_arrangement_of_their_own(): void
    {
        $this->actingAs($this->accountant)
            ->get(route('accountant.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('layout.can_customise', false)
                ->where('layout.save_url', null)
                ->where('layout.reset_url', null)
            );
    }

    /**
     * The sidebar is built from the company on the page, so the company has
     * to say what this reader may do with it. An assigned accountant may
     * upload, a customer may not, and an accountant carrying a mismatched
     * client pivot is refused outright rather than admitted into the workspace.
     */
    #[Test]
    public function a_company_says_whether_this_reader_may_upload_for_it(): void
    {
        $this->actingAs($this->accountant)
            ->get(route('accountant.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('company.can_upload', true));

        $this->actingAs($this->client)
            ->get(route('client.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('company.can_upload', false));

        $elsewhere = Company::factory()->create();
        $elsewhere->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        $this->actingAs($this->accountant)
            ->get(route('accountant.overview', $elsewhere))
            ->assertForbidden();

        $this->actingAs($this->accountant)
            ->get(route('accountant.imports.create', $elsewhere))
            ->assertForbidden();
    }

    #[Test]
    public function an_accountant_is_refused_a_company_that_is_not_theirs(): void
    {
        $other = Company::factory()->create();

        $this->actingAs($this->accountant)
            ->get(route('accountant.ledger', $other))
            ->assertForbidden();
    }

    #[Test]
    public function a_customer_cannot_read_their_company_through_the_staff_area(): void
    {
        $this->actingAs($this->client)
            ->get(route('accountant.overview', $this->company))
            ->assertForbidden();
    }

    /** Files one document for June 2026 and returns it. */
    private function file(): Document
    {
        $this->actingAs($this->client)
            ->post(route('client.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('фактура.pdf', 10)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertSessionHasNoErrors();

        return Document::query()->latest('id')->firstOrFail();
    }
}
