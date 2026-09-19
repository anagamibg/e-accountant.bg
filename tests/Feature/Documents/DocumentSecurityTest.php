<?php

namespace Tests\Feature\Documents;

use App\Enums\CompanyRole;
use App\Enums\DocumentType;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use ZipArchive;

/**
 * Security and resource-safety invariants for document storage and archiving:
 * orphan disk cleanup, bounded server-side MIME detection, total-batch size
 * enforcement, upload/archive throttling, private temp ZIP handling, checked
 * ZipArchive errors, synchronous archive caps, and side-effect-free HEAD.
 */
class DocumentSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $accountant;

    private User $client;

    /** @var array<int, string> */
    private array $tempFiles = [];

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

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        Document::flushEventListeners();
        Document::boot();
        Activity::flushEventListeners();
        Activity::boot();

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // 1. Orphan disk leak & unbounded client MIME type & max_total_kb & throttle
    // -------------------------------------------------------------------------

    #[Test]
    public function oversized_client_mime_type_uses_bounded_server_mime_and_never_leaves_orphans(): void
    {
        $source = (string) tempnam(sys_get_temp_dir(), 'ea-pdf-test-');
        file_put_contents($source, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        $this->tempFiles[] = $source;

        $oversizedClientMime = 'application/'.str_repeat('x', 250);
        $upload = new UploadedFile($source, 'invoice.pdf', $oversizedClientMime, null, true);

        $response = $this->actingAs($this->client)->post(
            route('client.documents.store', $this->company),
            [
                'files' => [$upload],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ],
        );

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $document = Document::query()->first();

        $this->assertNotNull($document, 'Document row must be persisted rather than failing with SQLSTATE[22001].');
        $this->assertNotNull($document->mime_type);
        $this->assertLessThanOrEqual(150, mb_strlen($document->mime_type));
        $this->assertNotSame($oversizedClientMime, $document->mime_type);
        $this->assertSame('application/pdf', $document->mime_type);
        Storage::disk('private')->assertExists($document->file_path);

        $this->assertSame(
            1,
            Activity::query()->where('event', 'documents.uploaded')->count(),
            'Successful upload must still record the documents.uploaded audit entry.',
        );
    }

    #[Test]
    public function database_failure_after_disk_write_deletes_the_uploaded_file_from_private_disk(): void
    {
        Document::creating(static function (): void {
            throw new RuntimeException('Simulated database insert failure.');
        });

        $response = $this->actingAs($this->client)->post(
            route('client.documents.store', $this->company),
            [
                'files' => [UploadedFile::fake()->create('orphan-check.pdf', 12)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ],
        );

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(0, Document::query()->count());
        $this->assertSame(
            [],
            Storage::disk('private')->allFiles(),
            'Failed Document::create() must delete the written file so no orphan remains on the private disk.',
        );
    }

    #[Test]
    public function batch_exceeding_max_total_kb_is_rejected_server_side(): void
    {
        config([
            'accounting.documents.max_size_kb' => 20480,
            'accounting.documents.max_total_kb' => 100,
        ]);

        // Each file is 50 KB (well under per-file limit), but 150 KB exceeds max_total_kb (100 KB).
        $response = $this->actingAs($this->client)->post(
            route('client.documents.store', $this->company),
            [
                'files' => [
                    UploadedFile::fake()->create('a.pdf', 50),
                    UploadedFile::fake()->create('b.pdf', 50),
                    UploadedFile::fake()->create('c.pdf', 50),
                ],
                'file_count' => 3,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ],
        );

        $response->assertSessionHasErrors('files');
        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function document_uploads_are_throttled(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->actingAs($this->client)
                ->post(route('client.documents.store', $this->company), [
                    'files' => [UploadedFile::fake()->create("doc-{$attempt}.pdf", 4)],
                    'file_count' => 1,
                    'type' => DocumentType::Invoice->value,
                    'year' => 2026,
                    'month' => 6,
                ])
                ->assertRedirect();
        }

        $this->actingAs($this->client)
            ->post(route('client.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('doc-11.pdf', 4)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertStatus(429);
    }

    // -------------------------------------------------------------------------
    // 2. Synchronous ZIP archiving DoS, private tmp, unchecked errors, HEAD
    // -------------------------------------------------------------------------

    #[Test]
    public function document_archive_downloads_are_throttled(): void
    {
        $this->seedDocument('invoice.pdf', 6);

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $response = $this->actingAs($this->client)
                ->get(route('client.documents.archive', $this->company));

            $response->assertOk();
            $response->streamedContent();
        }

        $this->actingAs($this->client)
            ->get(route('client.documents.archive', $this->company))
            ->assertStatus(429);
    }

    #[Test]
    public function archive_builds_temp_zip_inside_private_0700_tmp_directory_not_shared_tmp(): void
    {
        $document = $this->seedDocument('invoice.pdf', 6);

        $sharedTmpBefore = glob(sys_get_temp_dir().'/ea-documents-*') ?: [];

        $library = app(DocumentLibrary::class);
        $archive = $library->archive($this->company, [$document]);

        $this->assertNotNull($archive['path']);
        $this->tempFiles[] = $archive['path'];

        $expectedTmpDir = Storage::disk('private')->path('tmp');
        $resolvedTmpDir = realpath($expectedTmpDir);
        $resolvedArchive = realpath($archive['path']);

        $this->assertIsString($resolvedTmpDir, 'Private tmp directory must exist.');
        $this->assertIsString($resolvedArchive, 'Archive temp file must exist.');
        $this->assertStringStartsWith(
            $resolvedTmpDir.DIRECTORY_SEPARATOR,
            $resolvedArchive,
            'Archive temp file must live under storage/app/private/tmp, not shared /tmp.',
        );
        $this->assertSame(
            0700,
            fileperms($resolvedTmpDir) & 0777,
            'Private archive tmp directory must be restricted to 0700.',
        );

        $sharedTmpAfter = glob(sys_get_temp_dir().'/ea-documents-*') ?: [];
        $this->assertSame(
            $sharedTmpBefore,
            $sharedTmpAfter,
            'Shared system temp directory must never receive customer document archives.',
        );
    }

    #[Test]
    public function archive_cleans_up_temp_file_when_no_files_exist_on_disk_and_returns_404(): void
    {
        // Document row exists in DB, but the underlying file is missing on disk (entries === 0).
        Document::factory()->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->client->getKey(),
            'period_year' => 2026,
            'period_month' => 6,
            'file_path' => "companies/{$this->company->getKey()}/documents/2026/06/missing.pdf",
        ]);

        $sharedTmpBefore = glob(sys_get_temp_dir().'/ea-documents-*') ?: [];
        $privateTmpDir = Storage::disk('private')->path('tmp');

        $this->actingAs($this->client)
            ->get(route('client.documents.archive', $this->company))
            ->assertNotFound();

        $emptyResult = app(DocumentLibrary::class)->archive($this->company, Document::all());
        $this->assertSame(0, $emptyResult['entries']);
        $this->assertNull($emptyResult['path'], 'An empty archive must clean up and return a null path.');

        $this->assertSame(
            $sharedTmpBefore,
            glob(sys_get_temp_dir().'/ea-documents-*') ?: [],
            'No temp file may leak into shared /tmp on entries === 0.',
        );

        $privateLeftovers = is_dir($privateTmpDir)
            ? (glob($privateTmpDir.'/ea-documents-*') ?: [])
            : [];

        $this->assertSame(
            [],
            $privateLeftovers,
            'No temp file may remain in private tmp when archive aborts with 404.',
        );
    }

    #[Test]
    public function archive_cleans_up_temp_file_when_audit_logging_throws_before_download(): void
    {
        $this->seedDocument('invoice.pdf', 6);
        $privateTmpDir = Storage::disk('private')->path('tmp');
        $sharedTmpBefore = glob(sys_get_temp_dir().'/ea-documents-*') ?: [];

        Activity::creating(static function (Activity $activity): void {
            if ($activity->event === 'documents.archived') {
                throw new RuntimeException('Simulated audit failure after archive build.');
            }
        });

        $this->actingAs($this->client)
            ->get(route('client.documents.archive', $this->company))
            ->assertStatus(500);

        $this->assertSame(
            $sharedTmpBefore,
            glob(sys_get_temp_dir().'/ea-documents-*') ?: [],
            'No temp file may leak into shared /tmp when controller fails after archive build.',
        );
        $this->assertSame(
            [],
            is_dir($privateTmpDir) ? (glob($privateTmpDir.'/ea-documents-*') ?: []) : [],
            'Controller must delete the built archive temp file if audit logging or response creation throws.',
        );
    }

    #[Test]
    public function archive_throws_and_cleans_up_temp_file_when_zip_add_file_or_close_fails(): void
    {
        $document = $this->seedDocument('invoice.pdf', 6);
        $privateTmpDir = Storage::disk('private')->path('tmp');

        $failingAdd = new class extends DocumentLibrary
        {
            protected function makeZipArchive(): ZipArchive
            {
                return new class extends ZipArchive
                {
                    public function addFile(string $filepath, string $entryname = '', int $start = 0, int $length = 0, int $flags = ZipArchive::FL_OVERWRITE): bool
                    {
                        return false;
                    }
                };
            }
        };

        $threwOnAdd = false;

        try {
            $failingAdd->archive($this->company, [$document]);
        } catch (RuntimeException) {
            $threwOnAdd = true;
        }

        $this->assertTrue($threwOnAdd, 'A failed ZipArchive::addFile() must throw rather than silently continuing.');
        $this->assertSame(
            [],
            is_dir($privateTmpDir) ? (glob($privateTmpDir.'/ea-documents-*') ?: []) : [],
            'Temp file must be deleted when addFile() fails.',
        );

        $failingClose = new class extends DocumentLibrary
        {
            protected function makeZipArchive(): ZipArchive
            {
                return new class extends ZipArchive
                {
                    public function close(): bool
                    {
                        parent::close();

                        return false;
                    }
                };
            }
        };

        $threwOnClose = false;

        try {
            $failingClose->archive($this->company, [$document]);
        } catch (RuntimeException) {
            $threwOnClose = true;
        }

        $this->assertTrue($threwOnClose, 'A failed ZipArchive::close() must throw rather than serving a corrupt archive.');
        $this->assertSame(
            [],
            is_dir($privateTmpDir) ? (glob($privateTmpDir.'/ea-documents-*') ?: []) : [],
            'Temp file must be deleted when close() fails.',
        );
    }

    #[Test]
    public function archive_enforces_maximum_file_count_and_total_byte_caps(): void
    {
        $this->seedDocument('a.pdf', 6, 40);
        $this->seedDocument('b.pdf', 6, 40);
        $this->seedDocument('c.pdf', 6, 40);

        // File count cap: 3 files > max 2.
        config([
            'accounting.documents.archive_max_files' => 2,
            'accounting.documents.archive_max_bytes' => 10_000_000,
        ]);

        $this->actingAs($this->client)
            ->get(route('client.documents.archive', $this->company))
            ->assertRedirect(route('client.documents', $this->company))
            ->assertSessionHas('error');

        $this->actingAs($this->client)
            ->getJson(route('client.documents.archive', $this->company))
            ->assertStatus(422);

        $this->assertSame(0, Activity::query()->where('event', 'documents.archived')->count());

        // Total byte cap: 120 bytes > max 100 bytes.
        config([
            'accounting.documents.archive_max_files' => 100,
            'accounting.documents.archive_max_bytes' => 100,
        ]);

        $this->actingAs($this->client)
            ->get(route('client.documents.archive', $this->company))
            ->assertRedirect(route('client.documents', $this->company))
            ->assertSessionHas('error');

        $this->actingAs($this->client)
            ->getJson(route('client.documents.archive', $this->company))
            ->assertStatus(422);

        $this->assertSame(0, Activity::query()->where('event', 'documents.archived')->count());

        // Even if the DB file_size column is stale/under-reported, DocumentLibrary enforces
        // the byte cap against actual disk size and cleans up its temp file.
        Document::query()->update(['file_size' => 1]);
        $privateTmpDir = Storage::disk('private')->path('tmp');

        $this->actingAs($this->client)
            ->getJson(route('client.documents.archive', $this->company))
            ->assertStatus(422);

        $this->assertSame(
            [],
            is_dir($privateTmpDir) ? (glob($privateTmpDir.'/ea-documents-*') ?: []) : [],
            'Temp file must be cleaned up when DocumentLibrary rejects an archive exceeding disk byte caps.',
        );
    }

    #[Test]
    public function head_request_to_archive_does_not_build_zip_or_log_archive_download(): void
    {
        $this->seedDocument('invoice.pdf', 6);

        $spy = new class extends DocumentLibrary
        {
            public int $archiveCalls = 0;

            public function archive(Company $company, iterable $documents): array
            {
                $this->archiveCalls++;

                return parent::archive($company, $documents);
            }
        };

        $this->app->instance(DocumentLibrary::class, $spy);

        $response = $this->actingAs($this->client)
            ->head(route('client.documents.archive', $this->company));

        $response->assertOk();
        $this->assertSame('', $response->getContent());
        $this->assertSame(0, $spy->archiveCalls, 'HEAD requests must not synchronously build a ZIP archive.');
        $this->assertSame(
            0,
            Activity::query()->where('event', 'documents.archived')->count(),
            'HEAD requests must not log a documents.archived download event.',
        );
    }

    #[Test]
    public function safe_name_strips_control_bytes_preserves_extension_and_rejects_dot_only_after_truncation(): void
    {
        $this->assertSame('invoice.pdf', DocumentLibrary::safeName("invoice\x10\x13\x00\x7F.pdf"));
        $this->assertSame('passwd', DocumentLibrary::safeName('..\\..\\etc\\passwd'));
        $this->assertSame('document', DocumentLibrary::safeName(str_repeat('.', 200)));
        $this->assertSame('document.pdf', DocumentLibrary::safeName(str_repeat('.', 185).'.pdf'));

        $long = DocumentLibrary::safeName(str_repeat('a', 200).'.pdf');
        $this->assertLessThanOrEqual(180, mb_strlen($long, 'UTF-8'));
        $this->assertStringEndsWith('.pdf', $long);

        // A pre-existing document row containing ASCII 0x10/0x13 must still
        // download cleanly without Symfony HeaderUtils throwing HTTP 500.
        $legacy = $this->seedDocument('legacy.pdf', 6);
        Document::query()
            ->whereKey($legacy->getKey())
            ->update(['original_filename' => "bad\x10\x13name.pdf"]);

        $this->actingAs($this->client)
            ->get(route('client.documents.download', [$this->company, $legacy]))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    private function seedDocument(string $filename, int $month = 6, int $bytes = 32): Document
    {
        $path = "companies/{$this->company->getKey()}/documents/2026/".sprintf('%02d', $month).'/'.uniqid('', true).'-'.$filename;
        $contents = str_repeat('A', $bytes);
        Storage::disk('private')->put($path, $contents);

        return Document::factory()->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->client->getKey(),
            'type' => DocumentType::Invoice,
            'period_year' => 2026,
            'period_month' => $month,
            'original_filename' => $filename,
            'file_path' => $path,
            'file_size' => $bytes,
        ]);
    }
}
