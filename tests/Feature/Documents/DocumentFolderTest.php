<?php

namespace Tests\Feature\Documents;

use App\Enums\CompanyRole;
use App\Enums\DocumentType;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Notifications\DocumentsUploaded;
use App\Support\Period;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * The customer's own folder: filing documents, and taking them back out.
 */
class DocumentFolderTest extends TestCase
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

    #[Test]
    public function a_customer_files_documents_under_the_month_they_belong_to(): void
    {
        $response = $this->actingAs($this->client)->post(
            route('client.documents.store', $this->company),
            [
                'files' => [
                    UploadedFile::fake()->create('фактура 1024.pdf', 12),
                    UploadedFile::fake()->image('касова бележка.jpg'),
                ],
                'file_count' => 2,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
                'note' => 'Фактурата за наем е за два месеца.',
            ],
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $documents = Document::query()->get();

        $this->assertCount(2, $documents);
        $this->assertSame('Фактурата за наем е за два месеца.', $documents[0]->note);
        $this->assertSame(DocumentType::Invoice, $documents[0]->type);

        foreach ($documents as $document) {
            $this->assertStringStartsWith(
                "companies/{$this->company->getKey()}/documents/2026/06/",
                $document->file_path,
                'A document is filed in the folder of the month it belongs to.',
            );
            Storage::disk('private')->assertExists($document->file_path);
        }
    }

    #[Test]
    public function the_accountants_are_told_that_paperwork_arrived(): void
    {
        $this->upload();

        Notification::assertSentTo($this->accountant, DocumentsUploaded::class);
        Notification::assertNotSentTo($this->client, DocumentsUploaded::class);
    }

    #[Test]
    public function one_mail_is_sent_for_the_batch_rather_than_one_per_file(): void
    {
        $this->actingAs($this->client)->post(
            route('client.documents.store', $this->company),
            [
                'files' => [
                    UploadedFile::fake()->create('a.pdf', 4),
                    UploadedFile::fake()->create('b.pdf', 4),
                    UploadedFile::fake()->create('c.pdf', 4),
                ],
                'file_count' => 3,
                'type' => DocumentType::Receipt->value,
                'year' => 2026,
                'month' => 6,
            ],
        );

        Notification::assertSentToTimes($this->accountant, DocumentsUploaded::class, 1);
    }

    #[Test]
    public function the_folder_opens_a_year_at_a_time_and_then_a_month(): void
    {
        // Two, deliberately: a screen listing one row can lazy-load its way
        // through the per-row checks without anything complaining.
        $this->upload('фактура.pdf', 6);
        $this->upload('бележка.pdf', 7);

        // The top holds the years, and nothing else: a customer three years
        // in should not be handed every file they ever sent.
        $this->actingAs($this->client)
            ->get(route('client.documents', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('client/documents')
                ->where('can.upload', true)
                ->has('documents', 0)
                ->has('folders', 1)
                ->where('folders.0.year', 2026)
                ->where('folders.0.month', null)
                ->where('folders.0.files', 2)
                // What is in the folder, before it is opened.
                ->where('folders.0.mix', [
                    ['type' => 'invoice', 'label' => 'Фактура', 'count' => 2],
                ])
                ->where('total.files', 2));

        $this->actingAs($this->client)
            ->get(route('client.documents', [$this->company, 'year' => 2026]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('documents', 0)
                ->has('folders', 2)
                ->where('folders.0.month', 7)
                ->where('folders.1.month', 6));

        $this->actingAs($this->client)
            ->get(route('client.documents', [$this->company, 'year' => 2026, 'month' => 6]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('folders', 0)
                ->has('documents', 1)
                ->where('documents.0.original_filename', 'фактура.pdf')
                ->where('documents.0.type_label', 'Фактура')
                ->whereNot('documents.0.delete_url', null));
    }

    #[Test]
    public function filing_is_a_screen_of_its_own(): void
    {
        $this->upload('фактура.pdf', 6);

        // The folder is for reading: no form on it, only the way to one.
        $this->actingAs($this->client)
            ->get(route('client.documents', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('can.upload', true)
                ->missing('limits')
                ->missing('types')
                ->where('links.upload', route('client.documents.create', $this->company)));

        // Opened from a month, the form arrives set to that month.
        $this->actingAs($this->client)
            ->get(route('client.documents.create', [
                $this->company, 'year' => 2026, 'month' => 6,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('client/document-upload')
                ->where('defaults.year', 2026)
                ->where('defaults.month', 6)
                ->has('types', 6)
                ->where('links.back', route('client.documents', [
                    $this->company, 'year' => 2026, 'month' => 6,
                ])));
    }

    #[Test]
    public function only_someone_who_may_file_can_open_the_form(): void
    {
        $outsider = User::factory()->client()->create();

        $this->actingAs($outsider)
            ->get(route('client.documents.create', $this->company))
            ->assertForbidden();
    }

    #[Test]
    public function a_month_nobody_filed_anything_in_has_no_folder(): void
    {
        $this->upload('фактура.pdf', 6);

        $this->actingAs($this->client)
            ->get(route('client.documents', [$this->company, 'year' => 2026]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('folders', 1)
                ->where('folders.0.month', 6));
    }

    #[Test]
    public function the_last_document_of_a_month_takes_its_folder_with_it(): void
    {
        $june = $this->upload('фактура.pdf', 6);
        $this->upload('бележка.pdf', 7);

        // Out of the month, which no longer exists, and into the year, which
        // still does.
        $this->actingAs($this->client)
            ->delete(route('client.documents.destroy', [$this->company, $june]))
            ->assertRedirect(route('client.documents', [$this->company, 'year' => 2026]));

        $this->actingAs($this->client)
            ->delete(route('client.documents.destroy', [
                $this->company, Document::query()->firstOrFail(),
            ]))
            ->assertRedirect(route('client.documents', $this->company));
    }

    #[Test]
    public function the_accountant_reads_the_folder_and_downloads_a_document(): void
    {
        $document = $this->upload();

        $this->actingAs($this->accountant)
            ->get(route('client.documents', [$this->company, 'year' => 2026, 'month' => 6]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('client/documents')
                ->has('documents', 1)
                ->where('documents.0.original_filename', 'фактура 1024.pdf'));

        $response = $this->actingAs($this->accountant)
            ->get(route('client.documents.download', [$this->company, $document]));

        $response->assertOk();

        // The name travels in filename*, percent-encoded: assertDownload()
        // reads the ASCII fallback beside it, which a Cyrillic name has to
        // be transliterated into and so never matches.
        $this->assertStringContainsString(
            strtolower("filename*=utf-8''".rawurlencode('фактура 1024.pdf')),
            strtolower($response->headers->get('content-disposition') ?? ''),
        );
    }

    #[Test]
    public function a_month_comes_out_under_the_company_and_the_month(): void
    {
        $this->upload('юнска фактура.pdf', 6);
        $this->upload('юлска фактура.pdf', 7);

        $response = $this->actingAs($this->accountant)->get(
            route('client.documents.archive', $this->company).'?year=2026&month=6',
        );

        $response->assertOk();

        $this->assertSame(
            ["{$this->company->name}/2026/06/юнска фактура.pdf"],
            $this->entriesOf($response->streamedContent()),
            'Unzipped beside last month’s download it has to stay sorted, and '
                .'say whose paperwork it is.',
        );
    }

    #[Test]
    public function the_whole_folder_has_the_same_shape_as_one_month(): void
    {
        $this->upload('юнска фактура.pdf', 6);
        $this->upload('юлска фактура.pdf', 7);

        $response = $this->actingAs($this->accountant)
            ->get(route('client.documents.archive', $this->company));

        $response->assertOk();

        $this->assertSame(
            [
                "{$this->company->name}/2026/07/юлска фактура.pdf",
                "{$this->company->name}/2026/06/юнска фактура.pdf",
            ],
            $this->entriesOf($response->streamedContent()),
            'The archive follows the screen: the newest month first.',
        );
    }

    #[Test]
    public function two_documents_of_the_same_name_both_survive_the_archive(): void
    {
        $this->upload('фактура.pdf');
        $this->upload('фактура.pdf');

        $response = $this->actingAs($this->accountant)->get(
            route('client.documents.archive', $this->company).'?year=2026&month=6',
        );

        $this->assertSame(
            [
                "{$this->company->name}/2026/06/фактура.pdf",
                "{$this->company->name}/2026/06/фактура (2).pdf",
            ],
            $this->entriesOf($response->streamedContent()),
        );
    }

    /**
     * A name made of nothing but dots is still a path: every entry of a
     * company called '..' would land one directory above wherever the reader
     * unzipped it. Company names are set by staff, so this is not a
     * customer's doing, but the victim is whoever opens the archive.
     */
    #[Test]
    public function an_archive_never_reaches_above_the_folder_it_is_unzipped_into(): void
    {
        $this->company->forceFill(['name' => '..'])->save();
        $this->upload('фактура.pdf', 6);

        $response = $this->actingAs($this->accountant)->get(
            route('client.documents.archive', $this->company).'?year=2026&month=6',
        );

        $response->assertOk();

        $this->assertSame(
            ['document/2026/06/фактура.pdf'],
            $this->entriesOf($response->streamedContent()),
        );
    }

    #[Test]
    public function an_empty_month_has_no_archive(): void
    {
        $this->upload('фактура.pdf', 6);

        $this->actingAs($this->accountant)
            ->get(route('client.documents.archive', $this->company).'?year=2026&month=9')
            ->assertNotFound();
    }

    #[Test]
    public function the_folder_is_closed_to_someone_outside_the_company(): void
    {
        $outsider = User::factory()->client()->create();

        $this->actingAs($outsider)
            ->get(route('client.documents', $this->company))
            ->assertForbidden();

        $this->actingAs($outsider)
            ->post(route('client.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('invoice.pdf', 4)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertForbidden();

        $this->assertSame(0, Document::query()->count());
    }

    #[Test]
    public function a_customer_may_take_back_their_own_upload(): void
    {
        $document = $this->upload();

        $this->actingAs($this->client)
            ->delete(route('client.documents.destroy', [$this->company, $document]))
            ->assertRedirect();

        $this->assertSame(0, Document::query()->count());
        Storage::disk('private')->assertMissing($document->file_path);
    }

    #[Test]
    public function a_customer_may_not_remove_what_someone_else_filed(): void
    {
        $second = User::factory()->client()->create();
        $this->company->users()->attach($second, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        $document = $this->upload();

        $this->actingAs($second)
            ->delete(route('client.documents.destroy', [$this->company, $document]))
            ->assertForbidden();

        $this->assertSame(1, Document::query()->count());
    }

    #[Test]
    public function the_accountant_may_remove_any_of_the_companys_documents(): void
    {
        $document = $this->upload();

        $this->actingAs($this->accountant)
            ->delete(route('client.documents.destroy', [$this->company, $document]))
            ->assertRedirect();

        $this->assertSame(0, Document::query()->count());
    }

    #[Test]
    public function the_rules_accept_exactly_the_years_the_form_offers(): void
    {
        // The form ends at the year we are in, so the year after it is not a
        // typo to be filed away quietly — it is a year nobody could pick.
        $response = $this->actingAs($this->client)->post(
            route('client.documents.store', $this->company),
            [
                'files' => [UploadedFile::fake()->create('договор.pdf', 8)],
                'file_count' => 1,
                'type' => DocumentType::Contract->value,
                'year' => Period::latestSelectableYear(),
                'month' => 1,
            ],
        );

        $response->assertSessionHasNoErrors();

        $this->actingAs($this->client)
            ->post(route('client.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('договор.pdf', 8)],
                'file_count' => 1,
                'type' => DocumentType::Contract->value,
                'year' => Period::latestSelectableYear() + 1,
                'month' => 1,
            ])
            ->assertSessionHasErrors('year');

        $this->assertSame(1, Document::query()->count());
    }

    /**
     * PHP truncates $_FILES to max_file_uploads before any of the application
     * runs, so a batch over that limit arrives short and every rule about it
     * passes. Silently filing ten of a customer's fifteen invoices and then
     * telling them it went well is the worst failure this screen has.
     */
    #[Test]
    public function a_batch_the_server_only_half_received_is_refused(): void
    {
        $this->actingAs($this->client)
            ->post(route('client.documents.store', $this->company), [
                'files' => [
                    UploadedFile::fake()->create('a.pdf', 4),
                    UploadedFile::fake()->create('b.pdf', 4),
                ],
                // What the browser says it sent, which is not what arrived.
                'file_count' => 5,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertSessionHasErrors('files')
            ->assertSessionMissing('success');

        $this->assertSame(0, Document::query()->count());
    }

    /** The count the form sends is the only way the shortfall can be seen. */
    #[Test]
    public function the_upload_form_has_to_say_how_many_files_it_sent(): void
    {
        $this->actingAs($this->client)
            ->post(route('client.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('a.pdf', 4)],
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertSessionHasErrors('file_count');

        $this->assertSame(0, Document::query()->count());
    }

    /**
     * The document form offers fifteen and the import form three, so the
     * server has to be willing to take at least that many in one request.
     */
    #[Test]
    public function php_accepts_at_least_as_many_files_as_the_forms_offer(): void
    {
        $deployed = parse_ini_file(base_path('deploy/php.ini'));

        $this->assertIsArray($deployed);
        $this->assertGreaterThanOrEqual(
            (int) config('accounting.documents.max_files'),
            (int) $deployed['max_file_uploads'],
        );
        $this->assertGreaterThanOrEqual(
            (int) config('accounting.upload.max_files'),
            (int) $deployed['max_file_uploads'],
        );
    }

    #[Test]
    public function a_file_type_the_folder_does_not_take_is_refused(): void
    {
        $this->actingAs($this->client)
            ->post(route('client.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('script.php', 4)],
                'file_count' => 1,
                'type' => DocumentType::Other->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertSessionHasErrors('files.0');

        $this->assertSame(0, Document::query()->count());
    }

    #[Test]
    public function a_document_of_one_company_cannot_be_read_through_another(): void
    {
        $document = $this->upload();

        $other = Company::factory()->create();
        $other->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        $this->actingAs($this->client)
            ->get(route('client.documents.download', [$other, $document]))
            ->assertNotFound();
    }

    /** Files one document and returns it. */
    private function upload(string $filename = 'фактура 1024.pdf', int $month = 6): Document
    {
        $this->actingAs($this->client)->post(
            route('client.documents.store', $this->company),
            [
                'files' => [UploadedFile::fake()->create($filename, 10)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => $month,
            ],
        )->assertSessionHasNoErrors();

        return Document::query()->latest('id')->firstOrFail();
    }

    /**
     * The names inside a downloaded archive, in the order they were written.
     *
     * @return array<int, string>
     */
    private function entriesOf(string $contents): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ea-test-zip-');
        file_put_contents($path, $contents);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'The response is a readable archive.');

        $names = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }

        $zip->close();
        unlink($path);

        return $names;
    }
}
