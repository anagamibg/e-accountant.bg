<?php

namespace Tests\Feature\Imports;

use App\Enums\CompanyRole;
use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Imports\Contracts\ReportParser;
use App\Imports\Exceptions\ImportException;
use App\Imports\ParserRegistry;
use App\Imports\Support\Grid;
use App\Imports\Support\Pdf\BoundedFilterHelper;
use App\Imports\Support\ReportReader;
use App\Imports\Validation\ImportChecks;
use App\Jobs\ParseImportJob;
use App\Models\Account;
use App\Models\Company;
use App\Models\Import;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Notifications\ImportFailed;
use App\Notifications\NewDataAvailable;
use App\Services\ActiveDataQuery;
use App\Services\DashboardMetrics;
use App\Services\ImportService;
use App\Services\SupersedeService;
use App\Support\Period;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PrintedReportFixture;
use Tests\Support\ReportFixture;
use Tests\TestCase;
use ZipArchive;

/**
 * Security and data-integrity invariants across the import pipeline:
 * reader resource budgets, orphan file cleanup, safe error surfacing,
 * staged-ledger isolation, partial-overlap delete protection, and
 * atomic publish gating.
 */
class ImportSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $accountant;

    private User $superadmin;

    private User $client;

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        $this->company = Company::factory()->create([
            'name' => ReportFixture::COMPANY,
            'eik' => ReportFixture::EIK,
        ]);

        $this->accountant = User::factory()->accountant()->create();
        $this->superadmin = User::factory()->superadmin()->create();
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
            @unlink($file);
        }

        parent::tearDown();
        gc_collect_cycles();
    }

    // -------------------------------------------------------------------------
    // 1. Sparse XLSX coordinate amplification & ZIP / multi-sheet limits
    // -------------------------------------------------------------------------

    #[Test]
    public function sparse_xlsx_with_xfd1048576_is_bounded_and_reads_in_milliseconds(): void
    {
        $path = $this->makeSparseTrialBalanceXlsx(includeFarRow: true);

        // head() sees row 1 which contains XFD1 — without column bounds, width explodes to 16,384.
        $head = ReportReader::head($path, 30);
        $this->assertLessThanOrEqual(64, $head->width());
        $this->assertLessThanOrEqual(30, $head->rowCount());

        // full() must also bound XFD1048576 without hanging or expanding 1M x 16K cells.
        $started = microtime(true);
        $full = ReportReader::full($path);
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(2.0, $elapsed, 'Sparse XLSX should not amplify over empty coordinates.');
        $this->assertLessThanOrEqual(64, $full->width());
        $this->assertLessThanOrEqual(100_000, $full->rowCount());
        $this->assertSame('Оборотна ведомост - Синтетична', $full->text(0, 0));
    }

    #[Test]
    public function xlsx_zip_decompression_bomb_is_rejected_before_loading_worksheets(): void
    {
        // Configure a modest limit so the test stays fast while exercising the real check.
        config(['accounting.upload.max_uncompressed_bytes' => 2 * 1024 * 1024]);

        $path = $this->makeMultiSheetBombXlsx(sheets: 5, bytesPerSheet: 600 * 1024);

        try {
            ReportReader::head($path, 30);
            $this->fail('An XLSX whose total uncompressed ZIP size exceeds the budget must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function xlsx_reader_only_loads_the_first_worksheet(): void
    {
        // Sheet 1 is a valid trial balance; Sheet 2 contains invalid XML that would fail
        // if PhpSpreadsheet attempted to parse every worksheet in the workbook.
        $path = $this->makeTwoSheetXlsxWithCorruptSecondSheet();

        $head = ReportReader::head($path, 30);
        $this->assertSame('Оборотна ведомост - Синтетична', $head->text(0, 0));

        $full = ReportReader::full($path);
        $this->assertSame('Оборотна ведомост - Синтетична', $full->text(0, 0));
        $this->assertSame(16, $full->rowCount());
    }

    // -------------------------------------------------------------------------
    // 2. PDF DAG, cumulative stream decoding, LZW O(N^2), and sync sniff gate
    // -------------------------------------------------------------------------

    #[Test]
    public function pdf_dag_page_tree_amplification_is_rejected(): void
    {
        // 12-level 4-way DAG = 4^12 = 16,777,216 expanded pages in stock Smalot\PdfParser.
        $path = $this->makePdfPagesDag(levels: 12, fanout: 4);

        $started = microtime(true);

        try {
            ReportReader::head($path, 30);
            $this->fail('A PDF with a DAG page tree must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertLessThan(1.0, microtime(true) - $started);
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_cumulative_flate_stream_budget_rejects_multi_stream_bomb(): void
    {
        config(['accounting.upload.pdf_max_decoded_bytes' => 512 * 1024]);

        // 6 FlateDecode streams of 128 KB each = 768 KB total (each individually well under 64 MB).
        $path = $this->makePdfMultiStreamFlateBomb(streams: 6, decodedBytesEach: 128 * 1024);

        try {
            ReportReader::head($path, 30);
            $this->fail('A PDF whose cumulative decoded streams exceed the budget must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_lzw_clear_table_stream_is_bounded_in_linear_time(): void
    {
        // First verify the linear-time LZW decoder still decodes a valid LZW stream cleanly.
        $helper = new BoundedFilterHelper(maxLzwSteps: 5000);
        $validLzw = $this->packLzwCodes([256, ord('A'), ord('B'), ord('A'), ord('B'), 257]);
        $this->assertSame('ABAB', $helper->decodeFilter('LZWDecode', $validLzw, 1024));

        config(['accounting.upload.pdf_max_lzw_steps' => 5000]);

        // 10,000 repeated 9-bit clear-table (256) codes: emits 0 decoded bytes so per-stream
        // decodeMemoryLimit never fires on unfixed code.
        $path = $this->makePdfLzwClearCodeBomb(clearCodeCount: 10_000);

        $started = microtime(true);

        try {
            ReportReader::head($path, 30);
            $this->fail('A PDF LZW stream exceeding the code-step budget must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertLessThan(2.0, microtime(true) - $started);
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_excessive_object_count_is_rejected(): void
    {
        config(['accounting.upload.pdf_max_objects' => 25]);

        $path = $this->makePdfWithManyObjects(objectCount: 40);

        try {
            ReportReader::head($path, 30);
            $this->fail('A PDF with too many objects must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_tounicode_bfrange_and_bfchar_exceeding_cmap_limit_are_rejected(): void
    {
        config(['accounting.upload.pdf_max_cmap_entries' => 100]);

        // Uncompressed /ToUnicode stream with a bfrange span of 1,025 entries (> 100).
        $wideRangePath = $this->makePdfWithToUnicodeCMap(
            cmap: "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                ."1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
                ."1 beginbfrange\n<0000> <0400> <0041>\nendbfrange\n"
                ."endcmap\nend\nend",
            compressed: false,
        );

        try {
            ReportReader::head($wideRangePath, 30);
            $this->fail('A PDF Font /ToUnicode bfrange exceeding pdf_max_cmap_entries must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // Compressed /ToUnicode stream with a wide bfrange must also be rejected before Font::loadTranslateTable().
        $compressedWideRangePath = $this->makePdfWithToUnicodeCMap(
            cmap: "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                ."1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
                ."1 beginbfrange\n<0000> <0400> <0041>\nendbfrange\n"
                ."endcmap\nend\nend",
            compressed: true,
        );

        try {
            ReportReader::head($compressedWideRangePath, 30);
            $this->fail('A compressed /ToUnicode bfrange exceeding pdf_max_cmap_entries must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // Many bfchar entries exceeding pdf_max_cmap_entries must also be rejected.
        $bfchars = [];

        for ($i = 0; $i < 120; $i++) {
            $bfchars[] = sprintf('<%04X> <%04X>', $i, 0x0041 + ($i % 26));
        }

        $bfcharPath = $this->makePdfWithToUnicodeCMap(
            cmap: "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                ."1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
                ."120 beginbfchar\n".implode("\n", $bfchars)."\nendbfchar\n"
                ."endcmap\nend\nend",
            compressed: false,
        );

        try {
            ReportReader::head($bfcharPath, 30);
            $this->fail('A PDF Font /ToUnicode bfchar block exceeding pdf_max_cmap_entries must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_xref_stream_columns_w_and_rows_and_objstm_bounds_are_enforced(): void
    {
        config(['accounting.upload.pdf_max_objects' => 25]);

        // (a) XRef stream with excessive /DecodeParms /Columns (> 64).
        $wideColumnsPath = $this->makePdfWithXrefStream(
            w: [1, 2, 1],
            streamBytes: "\x02\x00\x00\x00\x00",
            decodeParms: '<< /Predictor 12 /Columns 500 >>',
        );

        try {
            ReportReader::head($wideColumnsPath, 30);
            $this->fail('An XRef stream with excessive /DecodeParms /Columns must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (b) XRef stream with excessive /W field width (> 8 bytes).
        $wideWPath = $this->makePdfWithXrefStream(
            w: [0, 500, 0],
            streamBytes: "\x01",
            decodeParms: null,
        );

        try {
            ReportReader::head($wideWPath, 30);
            $this->fail('An XRef stream with excessive /W field width must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (c) XRef stream with more rows than pdf_max_objects (60 rows > 25).
        $manyRowsPath = $this->makePdfWithXrefStream(
            w: [1, 2, 1],
            streamBytes: str_repeat("\x00\x00\x00\x00", 60),
            decodeParms: null,
        );

        try {
            ReportReader::head($manyRowsPath, 30);
            $this->fail('An XRef stream with more rows than pdf_max_objects must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (d) Single ObjStm containing 50 duplicate-ID sub-objects (bypasses post-loop count($this->objects) check).
        $duplicateObjStmPath = $this->makePdfWithObjStm(entryCount: 50, uniqueIds: false, nestingDepth: 1);

        try {
            ReportReader::head($duplicateObjStmPath, 30);
            $this->fail('An ObjStm containing more entries than pdf_max_objects must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (e) Single ObjStm containing deeply nested dictionaries (<<<<...>>>>) exceeding nesting cap.
        $nestedObjStmPath = $this->makePdfWithObjStm(entryCount: 1, uniqueIds: true, nestingDepth: 100);

        try {
            ReportReader::head($nestedObjStmPath, 30);
            $this->fail('An ObjStm with deeply nested dictionaries must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_multi_filter_flate_lzw_charges_intermediate_bytes_and_cumulative_lzw_steps(): void
    {
        // (a) Intermediate FlateDecode output followed by empty-output LZWDecode must be charged per stage.
        config([
            'accounting.upload.pdf_max_decoded_bytes' => 64 * 1024,
            'accounting.upload.pdf_max_lzw_steps' => 500_000,
        ]);

        // 4 streams each inflating via FlateDecode to ~30 KB of LZW clear-table codes (256) + EOD (257),
        // so LZWDecode returns '' (0 bytes) while FlateDecode already expanded 120 KB (> 64 KB).
        $flateLzwPath = $this->makePdfMultiStreamFlateLzwClearBomb(streams: 4, clearCodesEach: 26_000);

        try {
            ReportReader::head($flateLzwPath, 30);
            $this->fail('Multi-filter Flate+LZW streams must charge intermediate decoded bytes per stage.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (b) LZW step budget must be cumulative across all streams in the document (not reset per stream).
        config([
            'accounting.upload.pdf_max_decoded_bytes' => 512 * 1024,
            'accounting.upload.pdf_max_lzw_steps' => 500,
        ]);

        // 4 streams of 200 clear codes each = 804 total LZW steps (> 500), each stream individually <= 500.
        $cumulativeLzwPath = $this->makePdfMultiStreamLzwClearBomb(streams: 4, clearCodesEach: 200);

        try {
            ReportReader::head($cumulativeLzwPath, 30);
            $this->fail('LZW step budget must accumulate across all streams in the document.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_page_contents_aliasing_amplification_is_rejected(): void
    {
        config([
            'accounting.upload.pdf_max_decoded_bytes' => 128 * 1024,
            'accounting.upload.pdf_max_page_contents_entries' => 256,
            'accounting.upload.pdf_max_page_content_bytes' => 128 * 1024,
        ]);

        // (a) Single 16 KB stream aliased 20 times in inline /Contents [5 0 R ...] (= 320 KB > 128 KB).
        $inlineAliasPath = $this->makePdfWithAliasedPageContents(
            streamBytes: 16 * 1024,
            aliasCount: 20,
            indirectArray: false,
        );

        try {
            ReportReader::head($inlineAliasPath, 30);
            $this->fail('Inline /Contents array aliasing beyond decoded byte budget must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (b) Single 16 KB stream aliased 20 times via indirect /Contents array object.
        $indirectAliasPath = $this->makePdfWithAliasedPageContents(
            streamBytes: 16 * 1024,
            aliasCount: 20,
            indirectArray: true,
        );

        try {
            ReportReader::head($indirectAliasPath, 30);
            $this->fail('Indirect /Contents array aliasing beyond decoded byte budget must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (c) Excessive /Contents array cardinality (> 256 entries) even with tiny streams.
        $highCardinalityPath = $this->makePdfWithAliasedPageContents(
            streamBytes: 16,
            aliasCount: 300,
            indirectArray: false,
        );

        try {
            ReportReader::head($highCardinalityPath, 30);
            $this->fail('Excessive /Contents array cardinality must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }
    }

    #[Test]
    public function xlsx_exceeding_sync_uncompressed_budget_defers_to_queue_and_is_rejected_by_sync_head(): void
    {
        Queue::fake();

        config([
            'accounting.upload.sync_parse_max_bytes' => 2 * 1024 * 1024,
            'accounting.upload.sync_max_uncompressed_bytes' => 256 * 1024,
            'accounting.upload.max_uncompressed_bytes' => 2 * 1024 * 1024,
        ]);

        // Valid trial balance .xlsx padded with 400 KB of XML comment (> 256 KB sync cap, <= 2 MB queue cap).
        $path = $this->makeValidTrialBalanceXlsxWithXmlPadding(paddingBytes: 400 * 1024);

        // Direct synchronous head() must reject the file because it exceeds sync_max_uncompressed_bytes.
        try {
            ReportReader::head($path, 30);
            $this->fail('ReportReader::head() must enforce sync_max_uncompressed_bytes on XLSX files.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // HTTP upload must accept it (under 2 MB max_uncompressed_bytes) and defer sniffing/parsing to the queue.
        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.store', $this->company), [
                'files' => [new UploadedFile($path, 'padded-tb.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)],
                'year' => 2026,
                'month' => 6,
            ])
            ->assertRedirect();

        Queue::assertPushed(ParseImportJob::class);

        $import = Import::query()->firstOrFail();
        $this->assertSame(ImportStatus::Queued, $import->status);
        $this->assertNull($import->report_type);

        // The CLI queue worker path (parse() -> ReportReader::full()) uses max_uncompressed_bytes and succeeds.
        $parsed = app(ImportService::class)->parse($import);
        $this->assertSame(ImportStatus::Parsed, $parsed->status);
        $this->assertSame(ReportType::TrialBalance, $parsed->report_type);
        $this->assertSame(2, $parsed->row_count);
    }

    #[Test]
    public function import_service_store_sniffs_upload_before_persisting_to_private_disk(): void
    {
        $path = ReportFixture::trialBalance();
        $this->tempFiles[] = $path;
        $filesPresentDuringSniff = null;
        $companyId = $this->company->getKey();

        $inspectingRegistry = new class($companyId, $filesPresentDuringSniff) extends ParserRegistry
        {
            /** @var array<int, string>|null */
            private ?array $captured;

            /**
             * @param  array<int, string>|null  $captured
             */
            public function __construct(private readonly int $companyId, ?array &$captured)
            {
                parent::__construct();
                $this->captured = &$captured;
            }

            public function detectOrFail(Grid $head): ReportParser
            {
                $this->captured = Storage::disk('private')->allFiles("companies/{$this->companyId}/imports");

                throw new ImportException('Simulated crash during synchronous sniff');
            }
        };

        $service = new ImportService(
            $inspectingRegistry,
            app(ImportChecks::class),
            app(SupersedeService::class),
        );

        try {
            $service->store(
                $this->company,
                $this->accountant,
                new UploadedFile($path, 'tb.xls', null, null, true),
                2026,
                6,
            );
            $this->fail('Expected simulated sniff exception.');
        } catch (ImportException $exception) {
            $this->assertSame('Simulated crash during synchronous sniff', $exception->getMessage());
        }

        // At the moment synchronous sniffing ran, nothing may have been persisted to the private disk yet,
        // so even a PHP Fatal OOM cannot leave an unindexed orphan file behind.
        $this->assertSame([], $filesPresentDuringSniff);
        $this->assertSame([], Storage::disk('private')->allFiles("companies/{$companyId}/imports"));
    }

    #[Test]
    public function html_rowspan_colspan_amplification_csv_polyglot_xml_and_zip_preamble_are_blocked(): void
    {
        // (a) HTML-as-.xls with excessive rowspan (> 1000) must be rejected before Reader\Html loads it.
        $rowspanPath = $this->writeTempFile(
            '<html><body><table><tr><td rowspan="2000">1</td></tr></table></body></html>',
            '.xls',
        );

        try {
            ReportReader::head($rowspanPath, 30);
            $this->fail('HTML table with excessive rowspan must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (b) HTML-entity-encoded rowspan and excessive colspan must also be rejected.
        $entityRowspanPath = $this->writeTempFile(
            '<html><body><table><tr><td rowspan="&#50;000">1</td></tr></table></body></html>',
            '.xls',
        );

        try {
            ReportReader::head($entityRowspanPath, 30);
            $this->fail('HTML table with entity-encoded excessive rowspan must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        $colspanPath = $this->writeTempFile(
            '<table><tr><td colspan=2000>1</td></tr></table>',
            '.xls',
        );

        try {
            ReportReader::head($colspanPath, 30);
            $this->fail('HTML table with excessive colspan must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (c) CSV/HTML polyglot saved as .csv must be read as CSV, never routed to Reader\Html.
        $polyglotPath = $this->writeTempFile(
            "<x>;a;b\n<table><tr><td rowspan=\"5000000\">1</td></tr></table>;</x>",
            '.csv',
        );
        $polyglotGrid = ReportReader::head($polyglotPath, 30);
        $this->assertSame('<x>', $polyglotGrid->text(0, 0));

        // (d) Legitimate Микроинвест-style HTML-as-.xls table must still load cleanly.
        $validHtmlPath = $this->writeTempFile(
            '<html><head><meta charset="utf-8"></head><body><table><tr><td>Сметка</td><td>Дебит</td></tr><tr><td>401</td><td>100.00</td></tr></table></body></html>',
            '.xls',
        );
        $htmlGrid = ReportReader::head($validHtmlPath, 30);
        $this->assertSame('Сметка', $htmlGrid->text(0, 0));
        $this->assertSame('401', $htmlGrid->text(1, 0));

        // (e) Unsupported SpreadsheetML XML must not be loaded via Reader\Xml.
        $xmlSpreadsheetPath = $this->writeTempFile(
            '<?xml version="1.0"?><?mso-application progid="Excel.Sheet"?>'
            .'<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet">'
            .'<Worksheet ss:Name="Sheet1"><Table><Row><Cell><Data ss:Type="String">Оборотна ведомост - Синтетична</Data></Cell></Row></Table></Worksheet>'
            .'</Workbook>',
            '.xls',
        );

        try {
            ReportReader::head($xmlSpreadsheetPath, 30);
            $this->fail('Unsupported SpreadsheetML XML must not be parsed via Reader\\Xml.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_unreadable'), $exception->getMessage());
        }

        // (f) Real offset-adjusted preamble-prefixed ZIP bomb must not bypass container validation,
        // and even a small preamble-prefixed ZIP polyglot must be rejected.
        config(['accounting.upload.max_uncompressed_bytes' => 2 * 1024 * 1024]);
        $bombXlsx = $this->makeMultiSheetBombXlsx(sheets: 5, bytesPerSheet: 600 * 1024);
        $preambleBombPath = $this->prependZipPreamble($bombXlsx, 'PREAMBLE');

        try {
            ReportReader::validateContainer($preambleBombPath);
            $this->fail('A preamble-prefixed ZIP bomb must not bypass container validation.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        $smallXlsx = $this->makeSparseTrialBalanceXlsx(includeFarRow: false);
        $preambleSmallPath = $this->prependZipPreamble($smallXlsx, 'PREAMBLE');

        try {
            ReportReader::validateContainer($preambleSmallPath);
            $this->fail('A preamble-prefixed ZIP polyglot must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_unreadable'), $exception->getMessage());
        }
    }

    #[Test]
    public function pdf_review_hardening_guards_block_bypass_variants_and_preserve_pdf15_happy_paths(): void
    {
        // (a) Valid PDF 1.5+ with Flate-compressed XRef stream (PNG Up Predictor 12, /Columns 4, /W [1 2 1]) parses cleanly.
        $pdf15XrefPath = $this->makeValidPdf15WithXrefStream(withObjStm: false);
        $pdf15Grid = ReportReader::head($pdf15XrefPath, 30);
        $this->assertSame('PDF15-XREF-OK', $pdf15Grid->text(0, 0));

        // (b) Valid PDF 1.5+ with /Type /ObjStm compressed Catalog/Pages/Page objects parses cleanly.
        $pdf15ObjStmPath = $this->makeValidPdf15WithXrefStream(withObjStm: true);
        $objStmGrid = ReportReader::head($pdf15ObjStmPath, 30);
        $this->assertSame('PDF15-OBJSTM-OK', $objStmGrid->text(0, 0));

        // (c) CMap 4-token bfrange regex-desync payload (<0001><0000><00020000><0041>\n) and huge dest string are rejected.
        config(['accounting.upload.pdf_max_cmap_entries' => 100]);
        $desyncCmapPath = $this->makePdfWithToUnicodeCMap(
            cmap: "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                ."1 beginbfrange\n<0001><0000><00020000><0041>\nendbfrange\nendcmap\nend\nend",
            compressed: false,
        );

        try {
            ReportReader::head($desyncCmapPath, 30);
            $this->fail('4-token bfrange desync payload must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        $hugeDestCmapPath = $this->makePdfWithToUnicodeCMap(
            cmap: "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                .'1 beginbfchar'."\n<0041> <".str_repeat('0041', 40).">\nendbfchar\nendcmap\nend\nend",
            compressed: false,
        );

        try {
            ReportReader::head($hugeDestCmapPath, 30);
            $this->fail('Oversized CMap destination string must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (d) CMap bfrange array-dest, hex overflow, and valid small bfrange happy path.
        $hexOverflowPath = $this->makePdfWithToUnicodeCMap(
            cmap: "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                ."1 beginbfrange\n<0000> <100000000> <0041>\nendbfrange\nendcmap\nend\nend",
            compressed: false,
        );

        try {
            ReportReader::head($hexOverflowPath, 30);
            $this->fail('Hex-overflow bfrange must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        $validBfrangePath = $this->makePdfWithToUnicodeCMap(
            cmap: "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                ."1 begincodespacerange\n<0000> <00FF>\nendcodespacerange\n"
                ."1 beginbfrange\n<0000> <0002> <0041>\nendbfrange\nendcmap\nend\nend",
            compressed: false,
        );
        $this->assertSame('A', ReportReader::head($validBfrangePath, 30)->text(0, 0));

        // (e) Negative /Length backward offset jump must terminate cleanly without hanging or OOM.
        $negativeLengthPdf = "%PDF-1.7\n1 0 obj\n<< /Length 0 >>\nstream\nendstream\nendobj\n"
            ."2 0 obj\n<< /Length -42 >>\nstream\nXXXX\nendstream\nendobj\n";
        $negStart = strlen($negativeLengthPdf);
        $negativeLengthPdf .= "xref\n0 3\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \n"
            ."trailer\n<< /Size 3 /Root 1 0 R >>\nstartxref\n{$negStart}\n%%EOF";
        $negPath = $this->writeTempFile($negativeLengthPdf, '.pdf');

        try {
            ReportReader::head($negPath, 30);
            $this->fail('Malformed negative-/Length PDF must not succeed.');
        } catch (ImportException $exception) {
            $this->assertContains($exception->getMessage(), [
                __('imports.errors.pdf_unreadable'),
                __('imports.errors.file_too_large'),
                __('imports.errors.pdf_without_text'),
            ]);
        }

        // (f) Overlapping uncompressed streams must be charged against pdf_max_decoded_bytes.
        config(['accounting.upload.pdf_max_decoded_bytes' => 32 * 1024]);
        $overlapPath = $this->makePdfWithOverlappingUncompressedStreams(count: 10, payloadBytes: 8 * 1024);

        try {
            ReportReader::head($overlapPath, 30);
            $this->fail('Overlapping uncompressed streams exceeding pdf_max_decoded_bytes must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (g) Self-referencing Form XObject cycle must be rejected instead of recursing to OOM.
        config(['accounting.upload.pdf_max_decoded_bytes' => 512 * 1024]);
        $cyclicFormPath = $this->writeRawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Fm1 5 0 R >> >> /Contents 4 0 R >>',
            4 => "<< /Length 8 >>\nstream\n/Fm1 Do\nendstream",
            5 => "<< /Type /XObject /Subtype /Form /BBox [0 0 100 100] /Resources << /XObject << /Fm1 5 0 R >> >> /Length 8 >>\nstream\n/Fm1 Do\nendstream",
        ]);

        try {
            ReportReader::head($cyclicFormPath, 30);
            $this->fail('Self-referencing Form XObject cycle must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (h) ObjStm with spoofed /N 1 + 50 duplicate-ID pairs and literal-string nesting bypass must be rejected.
        config(['accounting.upload.pdf_max_objects' => 25]);
        $spoofedNPath = $this->makePdfWithObjStm(entryCount: 50, uniqueIds: false, nestingDepth: 1, declaredN: 1);

        try {
            ReportReader::head($spoofedNPath, 30);
            $this->fail('ObjStm with spoofed /N and > maxObjects pairs must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        $stringBypassSlice = '[ ( ( ) '.str_repeat('[', 80).str_repeat(']', 80).' ]';
        $stringBypassBody = "10 0\n{$stringBypassSlice}";
        $stringBypassCompressed = (string) gzcompress($stringBypassBody, 9);
        $stringBypassPath = $this->writeRawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => "<< /Length 0 >>\nstream\nendstream",
            5 => '<< /Type /ObjStm /N 1 /First 5 /Filter /FlateDecode /Length '.strlen($stringBypassCompressed)." >>\nstream\n{$stringBypassCompressed}\nendstream",
        ]);

        try {
            ReportReader::head($stringBypassPath, 30);
            $this->fail('ObjStm literal-string delimiter nesting bypass must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (i) Cross-page /Contents aliasing + content-stream escaped-paren DoS + classic xref free-entry flood.
        config([
            'accounting.upload.pdf_max_objects' => 100,
            'accounting.upload.pdf_max_decoded_bytes' => 128 * 1024,
            'accounting.upload.pdf_max_page_content_bytes' => 64 * 1024,
        ]);
        $crossPageStream = (string) gzcompress(str_repeat(' ', 48 * 1024), 9);
        $crossPagePath = $this->writeRawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 4 0 R 5 0 R 6 0 R] /Count 4 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 7 0 R >>',
            4 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 7 0 R >>',
            5 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 7 0 R >>',
            6 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 7 0 R >>',
            7 => '<< /Filter /FlateDecode /Length '.strlen($crossPageStream)." >>\nstream\n{$crossPageStream}\nendstream",
        ]);

        try {
            ReportReader::head($crossPagePath, 30);
            $this->fail('Cross-page /Contents aliasing exceeding pdf_max_decoded_bytes must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        $escapedParenContent = 'BT ('.str_repeat('\\)', 200).') Tj ET';
        $escapedParenPath = $this->writeRawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($escapedParenContent)." >>\nstream\n{$escapedParenContent}\nendstream",
        ]);

        try {
            ReportReader::head($escapedParenPath, 30);
            $this->fail('Content stream with excessive escaped parens must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (j) BoundedFilterHelper static dictionary COW immutability and resetBudget().
        $helper = new BoundedFilterHelper(maxLzwSteps: 20);
        $streamWithClear = $this->packLzwCodes([256, ord('A'), ord('B'), 258, 256, ord('C'), ord('D'), 257]);
        $this->assertSame('ABABCD', $helper->decodeFilter('LZWDecode', $streamWithClear, 1024));
        $helper->resetBudget();
        $this->assertSame('ABABCD', $helper->decodeFilter('LZWDecode', $streamWithClear, 1024));
    }

    #[Test]
    public function spreadsheet_review_hardening_blocks_html_dom_bypasses_sheet_aliasing_ole2_bombs_and_supports_extensionless_uploads(): void
    {
        // (a) HTML comment-swallow, attribute-quote-swallow, UTF-16LE transcoding, and cumulative area bombs are all rejected.
        $htmlBombs = [
            'comment swallow' => '<html><body><!-- rowspan=\' --><table><tr><td rowspan="999999">1</td></tr></table></body></html>',
            'quote swallow' => '<html><body><table><tr><td title="rowspan=" rowspan="999999">1</td></tr></table></body></html>',
            'semicolon-less hex entity' => '<html><body><table><tr><td rowspan="&#x32;000">1</td></tr></table></body></html>',
            'product bomb' => '<html><body><table><tr><td rowspan="200" colspan="200">1</td></tr></table></body></html>',
            'cumulative area bomb' => '<html><body><table><tr>'.str_repeat('<td rowspan="100" colspan="100">1</td>', 10).'</tr></table></body></html>',
            'utf-16le transcoding' => '<html><!-- encoding="UTF-16LE" -->'.(string) mb_convert_encoding('<table><tr><td rowspan="999999">X</td></tr></table></body></html>', 'UTF-16LE', 'UTF-8'),
        ];

        foreach ($htmlBombs as $label => $payload) {
            $path = $this->writeTempFile($payload, '.xls');

            try {
                ReportReader::head($path, 30);
                $this->fail("HTML bomb ({$label}) must be rejected.");
            } catch (ImportException $exception) {
                $this->assertContains($exception->getMessage(), [
                    __('imports.errors.file_too_large'),
                    __('imports.errors.file_unreadable'),
                ], "Unexpected error for {$label}");
            }
        }

        // (b) Non-table <p>/<br> flood returns an empty grid instead of allocating cells.
        $nonTablePath = $this->writeTempFile('<html><body>'.str_repeat('<p>x</p>', 500).'</body></html>', '.xls');
        $this->assertSame(0, ReportReader::head($nonTablePath, 30)->rowCount());

        // (c) Valid XHTML (XML declaration + <html>) and Windows-1251 HTML-as-.xls load cleanly.
        $xhtmlPath = $this->writeTempFile(
            '<?xml version="1.0" encoding="utf-8"?><html><body><table><tr><td>Сметка</td><td>100.00</td></tr></table></body></html>',
            '.xls',
        );
        $this->assertSame('Сметка', ReportReader::head($xhtmlPath, 30)->text(0, 0));

        $win1251Html = (string) mb_convert_encoding(
            '<html><body><table><tr><td>Доставчици</td><td>250.00</td></tr></table></body></html>',
            'Windows-1251',
            'UTF-8',
        );
        $win1251Path = $this->writeTempFile($win1251Html, '.xls');
        $this->assertSame('Доставчици', ReportReader::head($win1251Path, 30)->text(0, 0));

        // (d) XLSX worksheet-name aliasing bomb (duplicate / loosely equal "0" and "00") is rejected.
        $aliasedSheetsPath = $this->makeSparseTrialBalanceXlsx(includeFarRow: false);
        $zip = new ZipArchive;
        $zip->open($aliasedSheetsPath);
        $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
        $workbookXml = (string) preg_replace(
            '/<sheet [^>]+>/',
            '<sheet name="0" sheetId="1" r:id="rId1"/><sheet name="00" sheetId="2" r:id="rId1"/>',
            $workbookXml,
            1,
        );
        $zip->addFromString('xl/workbook.xml', $workbookXml);
        $zip->close();

        try {
            ReportReader::head($aliasedSheetsPath, 30);
            $this->fail('XLSX with loosely equal duplicate sheet names must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (e) Crafted 512-byte OLE2 CFB header with huge numFatSectors is rejected before OLERead.
        $ole2Header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\x00", 22)
            .pack('vv', 9, 6)
            .str_repeat("\x00", 10)
            .pack('V', 50_000_000)
            .str_repeat("\x00", 464);
        $ole2Path = $this->writeTempFile($ole2Header, '.xls');

        try {
            ReportReader::validateContainer($ole2Path);
            $this->fail('OLE2 file with numFatSectors exceeding physical file size must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame(__('imports.errors.file_too_large'), $exception->getMessage());
        }

        // (f) Extensionless PHP upload temp files sniff and store cleanly across XLS, XLSX, and PDF.
        $service = app(ImportService::class);
        $xlsSource = ReportFixture::trialBalance();
        $pdfSource = PrintedReportFixture::trialBalance();
        $xlsxSource = $this->makeSparseTrialBalanceXlsx(includeFarRow: false);
        $this->tempFiles[] = $xlsSource;
        $this->tempFiles[] = $pdfSource;

        foreach ([
            ['src' => $xlsSource, 'name' => 'report.xls'],
            ['src' => $xlsxSource, 'name' => 'report.xlsx'],
            ['src' => $pdfSource, 'name' => 'report.pdf'],
        ] as $case) {
            $extensionless = $this->writeTempFile((string) file_get_contents($case['src']), '');
            $import = $service->store(
                $this->company,
                $this->accountant,
                new UploadedFile($extensionless, $case['name'], null, null, true),
                2026,
                6,
            );
            $this->assertSame(ReportType::TrialBalance, $import->report_type, "Failed on extensionless {$case['name']}");
        }

        // (g) PruneFailedImportsCommand also removes stale Parsing/Queued rows (e.g. stranded after worker OOM).
        $stuckPath = "companies/{$this->company->id}/imports/stuck-oom.xlsx";
        Storage::disk('private')->put($stuckPath, 'payload');
        $stuck = Import::factory()->status(ImportStatus::Parsing)->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->accountant->getKey(),
            'file_path' => $stuckPath,
            'imported_at' => null,
            'created_at' => now()->subDays(45),
        ]);

        $this->artisan('imports:prune', ['--days' => 30])->assertSuccessful();

        $this->assertNull(Import::query()->find($stuck->getKey()));
        Storage::disk('private')->assertMissing($stuckPath);
    }

    #[Test]
    public function uploads_larger_than_sync_parse_max_bytes_defer_sniffing_to_the_queue(): void
    {
        Queue::fake();

        // Any realistic report exceeds 1 KB, exercising the > sync_parse_max_bytes path.
        config(['accounting.upload.sync_parse_max_bytes' => 1024]);

        $path = ReportFixture::trialBalance();
        $this->tempFiles[] = $path;

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.store', $this->company), [
                'files' => [new UploadedFile($path, 'large-tb.xls', null, null, true)],
                'year' => 2026,
                'month' => 6,
            ])
            ->assertRedirect();

        Queue::assertPushed(ParseImportJob::class);

        $import = Import::query()->firstOrFail();

        // The HTTP upload must not have run the heavy synchronous sniff.
        $this->assertSame(ImportStatus::Queued, $import->status);
        $this->assertNull($import->report_type);
        $this->assertNull($import->source_system);

        // Once the worker runs parse(), type, metadata, and rows are detected and persisted.
        $parsed = app(ImportService::class)->parse($import);

        $this->assertSame(ImportStatus::Parsed, $parsed->status);
        $this->assertSame(ReportType::TrialBalance, $parsed->report_type);
        $this->assertSame(ReportFixture::EIK, $parsed->detected_eik);
        $this->assertSame(6, $parsed->row_count);
        $this->assertFalse($parsed->summary['blocking']);
    }

    // -------------------------------------------------------------------------
    // 3. Orphan file cleanup, field normalization, and safe exception surfacing
    // -------------------------------------------------------------------------

    #[Test]
    public function rejected_upload_removes_stored_file_from_private_disk_and_hides_raw_paths(): void
    {
        // (a) Valid .xlsx whose content is not a supported accounting report.
        $unrecognisedXlsx = $this->makeTrialBalanceXls([
            ['Not a supported accounting report'],
            ['Column A', 'Column B'],
            ['1', '2'],
        ]);

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.store', $this->company), [
                'files' => [new UploadedFile($unrecognisedXlsx, 'unknown.xls', null, null, true)],
                'year' => 2026,
                'month' => 6,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertStringContainsString(__('imports.errors.unrecognised'), (string) session('error'));
        $this->assertSame(0, Import::query()->count());
        $this->assertSame(
            [],
            Storage::disk('private')->allFiles("companies/{$this->company->id}/imports"),
            'Rejected uploads must never leave orphaned files on the private disk.',
        );

        // (b) Corrupt .xlsx that passes MIME sniffing as xlsx but fails inside PhpSpreadsheet.
        $corruptXlsx = $this->makeCorruptWorkbookXlsx();

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.store', $this->company), [
                'files' => [new UploadedFile($corruptXlsx, 'corrupt.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)],
                'year' => 2026,
                'month' => 6,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $flashedError = (string) session('error');

        $this->assertSame(0, Import::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles("companies/{$this->company->id}/imports"));
        $this->assertStringNotContainsString(Storage::disk('private')->path(''), $flashedError);
        $this->assertStringNotContainsString('companies/', $flashedError);
        $this->assertStringNotContainsString('SQLSTATE', $flashedError);
        $this->assertStringContainsString(__('imports.errors.file_unreadable'), $flashedError);
    }

    #[Test]
    public function oversized_fields_are_truncated_and_parse_failures_never_leak_sql_or_server_paths(): void
    {
        Notification::fake();

        // Trial balance with 350-char company name and 350-char account name (> varchar(255)).
        $longCompany = str_repeat('А', 350);
        $longAccount = str_repeat('Б', 350);
        $tbPath = $this->makeTrialBalanceXls([
            ['Оборотна ведомост - Синтетична'],
            ['Период: 01.01.2026 - 30.06.2026'],
            ['Валута: Евро (€)'],
            ['Фирма: '.$longCompany],
            ['ЕИК:'.ReportFixture::EIK],
            ['Сметка', null, 'Салдо в началото на периода', null, 'Обороти през периода', null, 'Салдо в края на периода'],
            ['Код', 'Име', 'Дебит', 'Кредит', 'Дебит', 'Кредит', 'Дебит', 'Кредит'],
            ['401', $longAccount, null, null, 100.0, 100.0, null, null],
            [null, 'Общо за периода:', 0.0, 0.0, 100.0, 100.0, 0.0, 0.0],
        ]);

        $service = app(ImportService::class);
        $import = $service->store(
            $this->company,
            $this->accountant,
            new UploadedFile($tbPath, 'long-names.xls', null, null, true),
            2026,
            6,
        );
        $parsed = $service->parse($import);

        $this->assertSame(ImportStatus::Parsed, $parsed->status);
        $this->assertSame(255, mb_strlen((string) $parsed->detected_company_name));
        $this->assertSame(255, mb_strlen((string) $parsed->trialBalanceLines()->firstOrFail()->account_name));

        // Ledger with oversized doc_type (>20), doc_number (>50), leading_analytic (>500).
        $ledgerPath = $this->makeLedgerXlsWithOversizedStrings();
        $ledgerImport = $service->store(
            $this->company,
            $this->accountant,
            new UploadedFile($ledgerPath, 'long-ledger.xls', null, null, true),
            2026,
            6,
        );
        $parsedLedger = $service->parse($ledgerImport);

        $this->assertSame(ImportStatus::Parsed, $parsedLedger->status);
        $entry = $parsedLedger->ledgerEntries()->firstOrFail();
        $this->assertLessThanOrEqual(20, mb_strlen((string) $entry->doc_type));
        $this->assertLessThanOrEqual(50, mb_strlen((string) $entry->doc_number));
        $this->assertLessThanOrEqual(500, mb_strlen((string) $entry->leading_analytic));

        // Now force a raw failure during parse() (missing file on private disk) and verify
        // neither imports.error_message nor the ImportFailed email leaks internal paths.
        Storage::disk('private')->delete($parsed->file_path);
        $failed = $service->parse($parsed);

        $this->assertSame(ImportStatus::Failed, $failed->status);
        $this->assertNotEmpty($failed->error_message);
        $this->assertStringNotContainsString(Storage::disk('private')->path(''), (string) $failed->error_message);
        $this->assertStringNotContainsString('companies/', (string) $failed->error_message);
        $this->assertStringNotContainsString('SQLSTATE', (string) $failed->error_message);

        Notification::assertSentTo($this->accountant, ImportFailed::class, function (ImportFailed $notification): bool {
            $mail = $notification->toMail($this->accountant);
            $this->assertInstanceOf(MailMessage::class, $mail);
            $body = implode("\n", $mail->introLines);

            $this->assertStringNotContainsString('companies/', $body);
            $this->assertStringNotContainsString('SQLSTATE', $body);

            return true;
        });

        // Out-of-range decimal (> decimal(16,2)) fails cleanly with a safe message, never raw SQL.
        $overflowPath = $this->makeTrialBalanceXls([
            ['Оборотна ведомост - Синтетична'],
            ['Период: 01.01.2026 - 30.06.2026'],
            ['Валута: Евро (€)'],
            ['Фирма: '.ReportFixture::COMPANY],
            ['ЕИК:'.ReportFixture::EIK],
            ['Сметка', null, 'Салдо в началото на периода', null, 'Обороти през периода', null, 'Салдо в края на периода'],
            ['Код', 'Име', 'Дебит', 'Кредит', 'Дебит', 'Кредит', 'Дебит', 'Кредит'],
            ['401', 'Доставчици', null, null, 1e18, 1e18, null, null],
        ]);
        $overflowImport = $service->store(
            $this->company,
            $this->accountant,
            new UploadedFile($overflowPath, 'overflow.xls', null, null, true),
            2026,
            6,
        );
        $overflowFailed = $service->parse($overflowImport);

        $this->assertSame(ImportStatus::Failed, $overflowFailed->status);
        $this->assertSame(__('imports.errors.amount_out_of_range'), $overflowFailed->error_message);
        $this->assertStringNotContainsString('SQLSTATE', (string) $overflowFailed->error_message);
    }

    // -------------------------------------------------------------------------
    // 4. Supersede ledger must not poison unpublished staged imports
    // -------------------------------------------------------------------------

    #[Test]
    public function confirming_a_ledger_does_not_supersede_staged_rows_of_unpublished_ledgers(): void
    {
        $service = app(ImportService::class);

        // Upload and parse two overlapping ledgers before confirming either (standard batch workflow).
        $importA = $this->uploadAndParse(ReportFixture::ledger());
        $importB = $this->uploadAndParse(ReportFixture::ledger());

        $this->assertSame(ImportStatus::Parsed, $importA->status);
        $this->assertSame(ImportStatus::Parsed, $importB->status);

        // Confirm Import A first.
        $service->confirm($importA);

        // Import B is still Parsed (unpublished); its staged rows must NEVER be marked superseded.
        $this->assertSame(
            0,
            LedgerEntry::query()
                ->where('import_id', $importB->getKey())
                ->whereNotNull('superseded_by_import_id')
                ->count(),
            'Confirming Import A must not poison staged rows of unpublished Import B.',
        );

        // Now confirm Import B. Import B becomes active and supersedes Import A.
        $service->confirm($importB);

        $this->assertSame(ImportStatus::Imported, $importB->fresh()->status);
        $this->assertSame(ImportStatus::Superseded, $importA->fresh()->status);

        $activeCount = app(ActiveDataQuery::class)->ledger($this->company)->count();
        $this->assertSame(8, $activeCount, 'All rows of Import B must remain active after confirmation.');

        $period = new Period(
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2026-06-30'),
            'ytd',
        );
        $flows = app(DashboardMetrics::class)->flows($this->company->fresh(), $period);

        $this->assertSame(5000.0, $flows['revenue']);
        $this->assertSame(1000.0, $flows['expenses']);
    }

    // -------------------------------------------------------------------------
    // 5. Partial ledger overlap deletion, TOCTOU lock, and revert safety
    // -------------------------------------------------------------------------

    #[Test]
    public function partially_superseded_ledger_cannot_be_deleted_and_never_double_counts(): void
    {
        $service = app(ImportService::class);

        $janFebPath0 = $this->makeJanFebLedger(janAmount: 1000.0, febAmount: 2000.0);
        $janFebPathA = $this->makeJanFebLedger(janAmount: 1000.0, febAmount: 2500.0);
        $febOnlyPathB = $this->makeFebOnlyLedger(febAmount: 3000.0);

        $ledger0 = $service->confirm($this->uploadAndParse($janFebPath0, 2026, 2));
        $ledgerA = $service->confirm($this->uploadAndParse($janFebPathA, 2026, 2));
        $ledgerB = $service->confirm($this->uploadAndParse($febOnlyPathB, 2026, 2));

        // Ledger 0 is fully superseded by A; Ledger A has Jan active and Feb superseded by B.
        $this->assertSame(ImportStatus::Superseded, $ledger0->fresh()->status);
        $this->assertSame($ledgerA->getKey(), $ledger0->fresh()->superseded_by_id);
        $this->assertSame(ImportStatus::Imported, $ledgerA->fresh()->status);
        $this->assertNull($ledgerA->fresh()->superseded_by_id);
        $this->assertSame(ImportStatus::Imported, $ledgerB->fresh()->status);

        // Ledger A is partially superseded by Ledger B, so it is NOT newest in chain.
        $this->assertFalse($ledgerA->fresh()->isNewestInChain());
        $this->assertTrue($ledgerB->fresh()->isNewestInChain());

        // Staff list screens must hide delete_url for partially superseded Ledger A.
        $this->actingAs($this->accountant)
            ->get(route('accountant.companies.show', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('imports.0.id', $ledgerB->getKey())
                ->where('imports.0.delete_url', route('accountant.imports.destroy', $ledgerB))
                ->where('imports.1.id', $ledgerA->getKey())
                ->where('imports.1.delete_url', null)
            );

        // Both accountant and superadmin must be blocked from deleting Ledger A.
        $this->actingAs($this->accountant)
            ->delete(route('accountant.imports.destroy', $ledgerA))
            ->assertForbidden();

        $this->actingAs($this->superadmin)
            ->delete(route('superadmin.imports.destroy', $ledgerA))
            ->assertForbidden();

        // Direct service call must also refuse inside the locked transaction.
        $this->expectException(DomainException::class);

        try {
            $service->delete($ledgerA->fresh());
        } finally {
            $feb = new Period(
                CarbonImmutable::parse('2026-02-01'),
                CarbonImmutable::parse('2026-02-28'),
            );

            $febRevenue = (float) app(ActiveDataQuery::class)
                ->ledgerForPeriod($this->company, $feb)
                ->where('account_code', '703')
                ->sum('credit');

            $this->assertSame(3000.0, $febRevenue, 'February postings must never be double-counted.');
        }
    }

    #[Test]
    public function supersede_revert_never_restores_rows_covered_by_a_newer_active_ledger(): void
    {
        $service = app(ImportService::class);

        $ledger0 = $service->confirm($this->uploadAndParse($this->makeJanFebLedger(1000.0, 2000.0), 2026, 2));
        $ledgerA = $service->confirm($this->uploadAndParse($this->makeJanFebLedger(1000.0, 2500.0), 2026, 2));
        $ledgerB = $service->confirm($this->uploadAndParse($this->makeFebOnlyLedger(3000.0), 2026, 2));

        // Even if revert() is invoked directly on partially superseded Ledger A and A is deleted,
        // Ledger 0's Feb rows must stay superseded (pointing to Ledger B, not NULL) so Feb is not 2x.
        app(SupersedeService::class)->revert($ledgerA->fresh());
        $ledgerA->delete();

        $feb = new Period(
            CarbonImmutable::parse('2026-02-01'),
            CarbonImmutable::parse('2026-02-28'),
        );
        $jan = new Period(
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2026-01-31'),
        );

        $query = app(ActiveDataQuery::class);

        $febRevenue = (float) $query->ledgerForPeriod($this->company, $feb)
            ->where('account_code', '703')
            ->sum('credit');
        $janRevenue = (float) $query->ledgerForPeriod($this->company, $jan)
            ->where('account_code', '703')
            ->sum('credit');

        $this->assertSame(3000.0, $febRevenue, 'Ledger 0 Feb rows must not become active alongside Ledger B.');
        $this->assertSame(1000.0, $janRevenue, 'Uncovered Ledger 0 Jan rows should be restored.');

        // Verify Ledger 0's Feb rows were re-pointed to Ledger B (surviving ON DELETE SET NULL).
        $febPointingToB = LedgerEntry::query()
            ->where('import_id', $ledger0->getKey())
            ->whereBetween('entry_date', ['2026-02-01', '2026-02-28'])
            ->where('superseded_by_import_id', $ledgerB->getKey())
            ->count();

        $this->assertSame(2, $febPointingToB);
    }

    #[Test]
    public function stale_import_instance_cannot_bypass_delete_check_after_concurrent_supersede(): void
    {
        $service = app(ImportService::class);

        $first = $service->confirm($this->uploadAndParse(ReportFixture::trialBalance()));
        // Capture a stale in-memory copy where superseded_by_id is still null (TOCTOU simulation).
        $staleFirst = $first->fresh();
        $this->assertNull($staleFirst->superseded_by_id);

        // Concurrent confirm supersedes $first in the database.
        $second = $service->confirm($this->uploadAndParse(ReportFixture::trialBalance()));
        $this->assertSame($second->getKey(), $first->fresh()->superseded_by_id);

        try {
            $service->delete($staleFirst);
            $this->fail('Deleting a stale superseded import must throw DomainException after locking.');
        } catch (DomainException) {
            $this->assertNotNull($first->fresh());
            $this->assertSame(ImportStatus::Superseded, $first->fresh()->status);
            $this->assertSame(ImportStatus::Imported, $second->fresh()->status);
        }
    }

    // -------------------------------------------------------------------------
    // 6. Confirm blocking-check race & superadmin state bypass
    // -------------------------------------------------------------------------

    #[Test]
    public function parse_persists_blocking_checks_atomically_with_parsed_status(): void
    {
        $other = Company::factory()->create(['eik' => '111222333']);
        $other->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $service = app(ImportService::class);
        $path = ReportFixture::trialBalance();
        $this->tempFiles[] = $path;

        $import = $service->store(
            $other,
            $this->accountant,
            new UploadedFile($path, basename($path), null, null, true),
            2026,
            6,
        );

        $parsedSaves = [];

        Import::saving(function (Import $model) use (&$parsedSaves, $import): void {
            if ($model->getKey() === $import->getKey() && $model->status === ImportStatus::Parsed) {
                $parsedSaves[] = [
                    'has_blocking' => is_array($model->summary) && array_key_exists('blocking', $model->summary),
                    'blocking' => $model->summary['blocking'] ?? null,
                    'has_checks' => is_array($model->summary) && array_key_exists('checks', $model->summary),
                ];
            }
        });

        try {
            $service->parse($import);
        } finally {
            Import::flushEventListeners();
        }

        $this->assertCount(1, $parsedSaves, 'Status must transition to Parsed in a single save.');
        $this->assertTrue($parsedSaves[0]['has_blocking'], 'summary[blocking] must be written before status becomes Parsed.');
        $this->assertTrue($parsedSaves[0]['blocking']);
        $this->assertTrue($parsedSaves[0]['has_checks']);
    }

    #[Test]
    public function import_service_confirm_refuses_blocked_and_incomplete_parsed_imports(): void
    {
        $other = Company::factory()->create(['eik' => '111222333']);
        $other->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $service = app(ImportService::class);
        $blocked = $this->uploadAndParse(ReportFixture::trialBalance(), 2026, 6, $other);

        $this->assertTrue($blocked->summary['blocking']);

        try {
            $service->confirm($blocked);
            $this->fail('ImportService::confirm() must reject a blocked import.');
        } catch (DomainException) {
            $this->assertSame(ImportStatus::Parsed, $blocked->fresh()->status);
        }

        // A Parsed row missing summary['blocking'] must also fail closed.
        $incomplete = Import::factory()->status(ImportStatus::Parsed)->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->accountant->getKey(),
            'summary' => ['row_count' => 1],
            'imported_at' => null,
        ]);

        try {
            $service->confirm($incomplete);
            $this->fail('ImportService::confirm() must fail closed when summary[blocking] is absent.');
        } catch (DomainException) {
            $this->assertSame(ImportStatus::Parsed, $incomplete->fresh()->status);
        }
    }

    #[Test]
    public function superadmin_cannot_confirm_non_parsed_or_blocked_imports_without_emitting_audit_or_mail(): void
    {
        Notification::fake();

        $other = Company::factory()->create(['eik' => '111222333']);
        $otherClient = User::factory()->client()->create();
        $other->users()->attach($otherClient, ['role_in_company' => CompanyRole::Client->value]);
        $other->users()->attach($this->accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $nonConfirmable = [
            Import::factory()->status(ImportStatus::Queued)->create([
                'company_id' => $this->company->getKey(),
                'uploaded_by' => $this->accountant->getKey(),
                'imported_at' => null,
            ]),
            Import::factory()->status(ImportStatus::Parsing)->create([
                'company_id' => $this->company->getKey(),
                'uploaded_by' => $this->accountant->getKey(),
                'imported_at' => null,
            ]),
            Import::factory()->status(ImportStatus::Failed)->create([
                'company_id' => $this->company->getKey(),
                'uploaded_by' => $this->accountant->getKey(),
                'imported_at' => null,
            ]),
            Import::factory()->status(ImportStatus::Imported)->create([
                'company_id' => $this->company->getKey(),
                'uploaded_by' => $this->accountant->getKey(),
            ]),
            Import::factory()->status(ImportStatus::Superseded)->create([
                'company_id' => $this->company->getKey(),
                'uploaded_by' => $this->accountant->getKey(),
            ]),
            $this->uploadAndParse(ReportFixture::trialBalance(), 2026, 6, $other),
        ];

        foreach ($nonConfirmable as $import) {
            $originalStatus = $import->status;

            $this->actingAs($this->superadmin)
                ->post(route('superadmin.imports.confirm', $import), ['notify' => true])
                ->assertRedirect()
                ->assertSessionHas('error');

            $this->assertSame(
                $originalStatus,
                $import->fresh()->status,
                "Status changed unexpectedly for {$originalStatus->value} import.",
            );
        }

        $this->assertSame(
            0,
            Activity::query()->where('event', 'import.published')->count(),
            'No import.published audit row may be logged when confirm does not transition.',
        );

        Notification::assertNothingSent();
    }

    #[Test]
    public function double_submitting_confirm_only_logs_and_notifies_once(): void
    {
        Notification::fake();

        $import = $this->uploadAndParse(ReportFixture::trialBalance());

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.confirm', $import), ['notify' => true])
            ->assertRedirect(route('accountant.companies.show', $this->company))
            ->assertSessionHas('success');

        $this->actingAs($this->accountant)
            ->post(route('accountant.imports.confirm', $import), ['notify' => true])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(1, Activity::query()->where('event', 'import.published')->count());
        Notification::assertSentToTimes($this->client, NewDataAvailable::class, 1);
    }

    // -------------------------------------------------------------------------
    // Fixture builders
    // -------------------------------------------------------------------------

    private function uploadAndParse(
        string $path,
        int $year = 2026,
        int $month = 6,
        ?Company $company = null,
    ): Import {
        $this->tempFiles[] = $path;
        $company ??= $this->company;

        $service = app(ImportService::class);
        $file = new UploadedFile($path, basename($path), null, null, true);

        $import = $service->store($company, $this->accountant, $file, $year, $month);

        return $service->parse($import);
    }

    private function makeSparseTrialBalanceXlsx(bool $includeFarRow): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        $rows = [
            ['Оборотна ведомост - Синтетична'],
            ['Период: 01.01.2026 - 30.06.2026'],
            ['Валута: Евро (€)'],
            ['Фирма: '.ReportFixture::COMPANY],
            ['ЕИК:'.ReportFixture::EIK],
            ['Сметка', null, 'Салдо в началото на периода', null, 'Обороти през периода', null, 'Салдо в края на периода'],
            ['Код', 'Име', 'Дебит', 'Кредит', 'Дебит', 'Кредит', 'Дебит', 'Кредит'],
            ['401', 'Доставчици', null, null, 800.0, 1000.0, null, 200.0],
            ['411', 'Клиенти', 500.0, null, 5000.0, 4500.0, 1000.0, null],
            [null, 'Общо за периода:', 500.0, 0.0, 5800.0, 5500.0, 1000.0, 200.0],
        ];

        foreach ($rows as $rowIndex => $cells) {
            foreach ($cells as $colIndex => $value) {
                if ($value !== null) {
                    $sheet->setCellValue([$colIndex + 1, $rowIndex + 1], $value);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'sparse-xlsx-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        // Inject sparse cells at XFD1 and XFD1048576 directly in sheet1.xml.
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');

        $xml = str_replace(
            '</row>',
            '<c r="XFD1" t="n"><v>1</v></c></row>',
            $xml,
        );

        // Replace only the first </row> by restoring subsequent ones cleanly:
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $firstRowEnd = strpos($xml, '</row>');
        if ($firstRowEnd !== false) {
            $xml = substr_replace($xml, '<c r="XFD1" t="n"><v>1</v></c></row>', $firstRowEnd, 6);
        }

        if ($includeFarRow) {
            $xml = str_replace(
                '</sheetData>',
                '<row r="1048576"><c r="XFD1048576" t="n"><v>1</v></c></row></sheetData>',
                $xml,
            );
        }

        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();

        $this->tempFiles[] = $path;

        return $path;
    }

    private function makeMultiSheetBombXlsx(int $sheets, int $bytesPerSheet): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('Sheet1');
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'Оборотна ведомост - Синтетична');

        for ($i = 2; $i <= $sheets; $i++) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle("Sheet{$i}");
            $sheet->setCellValue('A1', 'Padding');
        }

        $path = tempnam(sys_get_temp_dir(), 'bomb-xlsx-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $zip = new ZipArchive;
        $zip->open($path);
        $padding = '<!--'.str_repeat('A', $bytesPerSheet).'-->';

        for ($i = 1; $i <= $sheets; $i++) {
            $name = "xl/worksheets/sheet{$i}.xml";
            $xml = (string) $zip->getFromName($name);
            $zip->addFromString($name, str_replace('</worksheet>', $padding.'</worksheet>', $xml));
        }

        $zip->close();
        $this->tempFiles[] = $path;

        return $path;
    }

    private function makeCorruptWorkbookXlsx(): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'Placeholder');

        $path = tempnam(sys_get_temp_dir(), 'corrupt-wb-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/workbook.xml', '<workbook><unclosed');
        $zip->close();

        $this->tempFiles[] = $path;

        return $path;
    }

    private function makeTwoSheetXlsxWithCorruptSecondSheet(): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('First');

        $rows = [
            ['Оборотна ведомост - Синтетична'],
            ['Период: 01.01.2026 - 30.06.2026'],
            ['Валута: Евро (€)'],
            ['Фирма: '.ReportFixture::COMPANY],
            ['ЕИК:'.ReportFixture::EIK],
            ['Сметка', null, 'Салдо в началото на периода', null, 'Обороти през периода', null, 'Салдо в края на периода'],
            ['Код', 'Име', 'Дебит', 'Кредит', 'Дебит', 'Кредит', 'Дебит', 'Кредит'],
            ['101', 'Основен капитал', null, 1300.0, null, null, null, 1300.0],
            ['401', 'Доставчици', null, null, 800.0, 1000.0, null, 200.0],
            ['411', 'Клиенти', 500.0, null, 5000.0, 4500.0, 1000.0, null],
            ['503', 'Банка', 800.0, null, 4500.0, 800.0, 4500.0, null],
            ['602', 'Разходи', null, null, 1000.0, null, 1000.0, null],
            ['703', 'Приходи', null, null, null, 5000.0, null, 5000.0],
            [null, 'Общо за периода:', 1300.0, 1300.0, 11300.0, 11300.0, 6500.0, 6500.0],
            [],
            ['Съставител'],
        ];

        foreach ($rows as $rowIndex => $cells) {
            foreach ($cells as $colIndex => $value) {
                if ($value !== null) {
                    $sheet1->setCellValue([$colIndex + 1, $rowIndex + 1], $value);
                }
            }
        }

        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Second');
        $sheet2->setCellValue('A1', 'Unused');

        $path = tempnam(sys_get_temp_dir(), 'twosheet-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        // Corrupt sheet2.xml with broken XML so PhpSpreadsheet fails if it tries to load Sheet 2.
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/worksheets/sheet2.xml', '<worksheet><broken');
        $zip->close();

        $this->tempFiles[] = $path;

        return $path;
    }

    private function makePdfPagesDag(int $levels, int $fanout): string
    {
        // Object 1: Catalog -> Pages 2
        // Objects 2..(1 + $levels): Pages nodes, each referencing the next level $fanout times
        // Object ($levels + 2): Leaf Page -> empty content stream ($levels + 3)
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
        ];

        for ($level = 0; $level < $levels; $level++) {
            $objId = 2 + $level;
            $childId = $objId + 1;
            $kids = implode(' ', array_fill(0, $fanout, "{$childId} 0 R"));
            $count = $fanout ** ($levels - $level);
            $parent = $level === 0 ? '' : ' /Parent '.($objId - 1).' 0 R';
            $objects[$objId] = "<< /Type /Pages{$parent} /Kids [{$kids}] /Count {$count} >>";
        }

        $leafPageId = 2 + $levels;
        $contentId = $leafPageId + 1;
        $objects[$leafPageId] = '<< /Type /Page /Parent '.($leafPageId - 1)." 0 R /MediaBox [0 0 595 842] /Contents {$contentId} 0 R >>";
        $objects[$contentId] = "<< /Length 0 >>\nstream\nendstream";

        return $this->writeRawPdf($objects);
    }

    private function makePdfMultiStreamFlateBomb(int $streams, int $decodedBytesEach): string
    {
        $compressed = (string) gzcompress(str_repeat('A', $decodedBytesEach), 9);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => "<< /Length 0 >>\nstream\nendstream",
        ];

        for ($i = 0; $i < $streams; $i++) {
            $id = 5 + $i;
            $objects[$id] = '<< /Filter /FlateDecode /Length '.strlen($compressed)." >>\nstream\n".$compressed."\nendstream";
        }

        return $this->writeRawPdf($objects);
    }

    private function makePdfLzwClearCodeBomb(int $clearCodeCount): string
    {
        // Pack $clearCodeCount 9-bit clear-table codes (256) followed by EOD (257).
        $codes = array_fill(0, $clearCodeCount, 256);
        $codes[] = 257;
        $bytes = $this->packLzwCodes($codes);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => '<< /Filter /LZWDecode /Length '.strlen($bytes)." >>\nstream\n".$bytes."\nendstream",
        ];

        return $this->writeRawPdf($objects);
    }

    /**
     * @param  array<int, int>  $codes
     */
    private function packLzwCodes(array $codes): string
    {
        $buffer = 0;
        $bits = 0;
        $bytes = '';

        foreach ($codes as $code) {
            $buffer = ($buffer << 9) | $code;
            $bits += 9;

            while ($bits >= 8) {
                $bits -= 8;
                $bytes .= chr(($buffer >> $bits) & 0xFF);
            }
        }

        if ($bits > 0) {
            $bytes .= chr(($buffer << (8 - $bits)) & 0xFF);
        }

        return $bytes;
    }

    private function makePdfWithManyObjects(int $objectCount): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => "<< /Length 0 >>\nstream\nendstream",
        ];

        for ($id = 5; $id <= $objectCount; $id++) {
            $objects[$id] = '<< /Dummy '.$id.' >>';
        }

        return $this->writeRawPdf($objects);
    }

    /**
     * @param  array<int, string>  $objects
     */
    private function writeRawPdf(array $objects): string
    {
        ksort($objects);

        $pdf = "%PDF-1.7\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $start = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$start}\n%%EOF";

        $path = tempnam(sys_get_temp_dir(), 'sec-pdf-').'.pdf';
        file_put_contents($path, $pdf);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function makeTrialBalanceXls(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $cells) {
            foreach ($cells as $colIndex => $value) {
                if ($value !== null) {
                    $sheet->setCellValue([$colIndex + 1, $rowIndex + 1], $value);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'sec-tb-').'.xls';
        (new Xls($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
        $this->tempFiles[] = $path;

        return $path;
    }

    private function makeLedgerXlsWithOversizedStrings(): string
    {
        $rows = [
            ['Синтетична хронологична ведомост'],
            ['Период: 01.01.2026 - 30.06.2026'],
            ['Валута: Евро (€)'],
            ['Фирма: '.ReportFixture::COMPANY],
            ['ЕИК:'.ReportFixture::EIK],
            [
                'Дата', 'Док', 'Док. N', 'Кол Дебит', 'Кол Кредит', 'Салдо Кол',
                'Коресп. сметка', 'Коресп. аналит. признак', 'Водещ аналит. признак',
                'Коментар', 'Обороти Дебит', 'Обороти Кредит', 'Салдо',
            ],
            ['411 - Клиенти'],
            ['31.01.2026', str_repeat('Д', 40), str_repeat('9', 100), 1.0, null, 1.0, 703.0, str_repeat('К', 650), str_repeat('В', 700), str_repeat('М', 1000), 5000.0, null, 5000.0],
            ['Обороти през периода', null, null, 1.0, null, null, null, null, null, null, 5000.0, null],
            ['703 - Приходи'],
            ['31.01.2026', str_repeat('Д', 40), str_repeat('9', 100), null, 1.0, -1.0, 411.0, str_repeat('В', 700), str_repeat('К', 650), str_repeat('М', 1000), null, 5000.0, -5000.0],
            ['Обороти през периода', null, null, null, 1.0, null, null, null, null, null, null, 5000.0],
        ];

        return $this->makeTrialBalanceXls($rows);
    }

    private function makeJanFebLedger(float $janAmount, float $febAmount): string
    {
        $total = $janAmount + $febAmount;

        $rows = [
            ['Синтетична хронологична ведомост'],
            ['Период: 01.01.2026 - 28.02.2026'],
            ['Валута: Евро (€)'],
            ['Фирма: '.ReportFixture::COMPANY],
            ['ЕИК:'.ReportFixture::EIK],
            [
                'Дата', 'Док', 'Док. N', 'Кол Дебит', 'Кол Кредит', 'Салдо Кол',
                'Коресп. сметка', 'Коресп. аналит. признак', 'Водещ аналит. признак',
                'Коментар', 'Обороти Дебит', 'Обороти Кредит', 'Салдо',
            ],
            ['411 - Клиенти'],
            ['15.01.2026', '-ФЕ', 1001.0, 1.0, null, 1.0, 703.0, 'ПРИХОДИ:703 Услуги', 'КЛИЕНТИ:Клиент', null, $janAmount, null, $janAmount],
            ['15.02.2026', '-ФЕ', 1002.0, 1.0, null, 2.0, 703.0, 'ПРИХОДИ:703 Услуги', 'КЛИЕНТИ:Клиент', null, $febAmount, null, $total],
            ['Обороти през периода', null, null, 2.0, null, null, null, null, null, null, $total, null],
            ['703 - Приходи от продажби на услуги'],
            ['15.01.2026', '-ФЕ', 1001.0, null, 1.0, -1.0, 411.0, 'КЛИЕНТИ:Клиент', 'ПРИХОДИ:703 Услуги', null, null, $janAmount, -$janAmount],
            ['15.02.2026', '-ФЕ', 1002.0, null, 1.0, -2.0, 411.0, 'КЛИЕНТИ:Клиент', 'ПРИХОДИ:703 Услуги', null, null, $febAmount, -$total],
            ['Обороти през периода', null, null, null, 2.0, null, null, null, null, null, null, $total],
        ];

        return $this->makeTrialBalanceXls($rows);
    }

    private function makeFebOnlyLedger(float $febAmount): string
    {
        $rows = [
            ['Синтетична хронологична ведомост'],
            ['Период: 01.02.2026 - 28.02.2026'],
            ['Валута: Евро (€)'],
            ['Фирма: '.ReportFixture::COMPANY],
            ['ЕИК:'.ReportFixture::EIK],
            [
                'Дата', 'Док', 'Док. N', 'Кол Дебит', 'Кол Кредит', 'Салдо Кол',
                'Коресп. сметка', 'Коресп. аналит. признак', 'Водещ аналит. признак',
                'Коментар', 'Обороти Дебит', 'Обороти Кредит', 'Салдо',
            ],
            ['411 - Клиенти'],
            ['15.02.2026', '-ФЕ', 2002.0, 1.0, null, 1.0, 703.0, 'ПРИХОДИ:703 Услуги', 'КЛИЕНТИ:Клиент', null, $febAmount, null, $febAmount],
            ['Обороти през периода', null, null, 1.0, null, null, null, null, null, null, $febAmount, null],
            ['703 - Приходи от продажби на услуги'],
            ['15.02.2026', '-ФЕ', 2002.0, null, 1.0, -1.0, 411.0, 'КЛИЕНТИ:Клиент', 'ПРИХОДИ:703 Услуги', null, null, $febAmount, -$febAmount],
            ['Обороти през периода', null, null, null, 1.0, null, null, null, null, null, null, $febAmount],
        ];

        return $this->makeTrialBalanceXls($rows);
    }

    private function makePdfWithToUnicodeCMap(string $cmap, bool $compressed): string
    {
        if ($compressed) {
            $streamData = (string) gzcompress($cmap, 9);
            $cmapObject = '<< /Filter /FlateDecode /Length '.strlen($streamData)." >>\nstream\n".$streamData."\nendstream";
        } else {
            $cmapObject = '<< /Length '.strlen($cmap)." >>\nstream\n".$cmap."\nendstream";
        }

        $content = "BT /F1 8 Tf 1 0 0 1 50 700 Tm <0000> Tj ET\n";

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream",
            5 => '<< /Type /Font /Subtype /Type0 /BaseFont /TestFont /ToUnicode 6 0 R >>',
            6 => $cmapObject,
        ];

        return $this->writeRawPdf($objects);
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $w
     */
    private function makePdfWithXrefStream(array $w, string $streamBytes, ?string $decodeParms): string
    {
        $pdf = "%PDF-1.7\n";
        $obj1Offset = strlen($pdf);
        $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $pdf .= "2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n";

        $xrefOffset = strlen($pdf);
        $compressed = (string) gzcompress($streamBytes, 9);
        $parmsPart = $decodeParms !== null ? " /DecodeParms {$decodeParms}" : '';
        $pdf .= '3 0 obj'."\n"
            ."<< /Type /XRef /Size 4 /Root 1 0 R /W [{$w[0]} {$w[1]} {$w[2]}]{$parmsPart} /Filter /FlateDecode /Length ".strlen($compressed)." >>\n"
            ."stream\n{$compressed}\nendstream\nendobj\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF";

        unset($obj1Offset);

        return $this->writeTempFile($pdf, '.pdf');
    }

    private function makePdfWithObjStm(int $entryCount, bool $uniqueIds, int $nestingDepth, ?int $declaredN = null): string
    {
        $dict = str_repeat('<< /A ', $nestingDepth).'1'.str_repeat(' >>', $nestingDepth);
        $indexParts = [];
        $bodyParts = [];
        $offset = 0;

        for ($i = 0; $i < $entryCount; $i++) {
            $objId = $uniqueIds ? (10 + $i) : 10;
            $indexParts[] = "{$objId} {$offset}";
            $bodyParts[] = $dict;
            $offset += strlen($dict) + 1;
        }

        $headerIndex = implode(' ', $indexParts)."\n";
        $first = strlen($headerIndex);
        $rawObjStm = $headerIndex.implode("\n", $bodyParts);
        $compressed = (string) gzcompress($rawObjStm, 9);
        $nValue = $declaredN ?? $entryCount;

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => "<< /Length 0 >>\nstream\nendstream",
            5 => "<< /Type /ObjStm /N {$nValue} /First {$first} /Filter /FlateDecode /Length ".strlen($compressed)." >>\nstream\n{$compressed}\nendstream",
        ];

        return $this->writeRawPdf($objects);
    }

    private function makePdfMultiStreamFlateLzwClearBomb(int $streams, int $clearCodesEach): string
    {
        $codes = array_fill(0, $clearCodesEach, 256);
        $codes[] = 257;
        $lzwPayload = $this->packLzwCodes($codes);
        $flatePayload = (string) gzcompress($lzwPayload, 9);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => "<< /Length 0 >>\nstream\nendstream",
        ];

        for ($i = 0; $i < $streams; $i++) {
            $objects[5 + $i] = '<< /Filter [/FlateDecode /LZWDecode] /Length '.strlen($flatePayload)." >>\nstream\n{$flatePayload}\nendstream";
        }

        return $this->writeRawPdf($objects);
    }

    private function makePdfMultiStreamLzwClearBomb(int $streams, int $clearCodesEach): string
    {
        $codes = array_fill(0, $clearCodesEach, 256);
        $codes[] = 257;
        $lzwPayload = $this->packLzwCodes($codes);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
            4 => "<< /Length 0 >>\nstream\nendstream",
        ];

        for ($i = 0; $i < $streams; $i++) {
            $objects[5 + $i] = '<< /Filter /LZWDecode /Length '.strlen($lzwPayload)." >>\nstream\n{$lzwPayload}\nendstream";
        }

        return $this->writeRawPdf($objects);
    }

    private function makePdfWithAliasedPageContents(int $streamBytes, int $aliasCount, bool $indirectArray): string
    {
        $rawContent = str_repeat(' ', max(0, $streamBytes));
        $compressed = (string) gzcompress($rawContent, 9);
        $refs = implode(' ', array_fill(0, $aliasCount, '4 0 R'));

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            4 => '<< /Filter /FlateDecode /Length '.strlen($compressed)." >>\nstream\n{$compressed}\nendstream",
        ];

        if ($indirectArray) {
            $objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 5 0 R >>';
            $objects[5] = "[{$refs}]";
        } else {
            $objects[3] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents [{$refs}] >>";
        }

        return $this->writeRawPdf($objects);
    }

    private function makeValidTrialBalanceXlsxWithXmlPadding(int $paddingBytes): string
    {
        $path = $this->makeSparseTrialBalanceXlsx(includeFarRow: false);

        $zip = new ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $padding = '<!--'.str_repeat('A', $paddingBytes).'-->';
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</worksheet>', $padding.'</worksheet>', $xml));
        $zip->close();

        return $path;
    }

    private function prependZipPreamble(string $zipPath, string $preamble): string
    {
        $raw = (string) file_get_contents($zipPath);
        $shift = strlen($preamble);
        $eocd = strrpos($raw, "PK\x05\x06");
        $this->assertNotFalse($eocd);

        $cdSize = unpack('V', substr($raw, $eocd + 12, 4))[1];
        $cdOffset = unpack('V', substr($raw, $eocd + 16, 4))[1];
        $pos = $cdOffset;

        while ($pos < $cdOffset + $cdSize) {
            $localHeaderOffset = unpack('V', substr($raw, $pos + 42, 4))[1];
            $raw = substr_replace($raw, pack('V', $localHeaderOffset + $shift), $pos + 42, 4);
            $nameLen = unpack('v', substr($raw, $pos + 28, 2))[1];
            $extraLen = unpack('v', substr($raw, $pos + 30, 2))[1];
            $commentLen = unpack('v', substr($raw, $pos + 32, 2))[1];
            $pos += 46 + $nameLen + $extraLen + $commentLen;
        }

        $raw = substr_replace($raw, pack('V', $cdOffset + $shift), $eocd + 16, 4);

        return $this->writeTempFile($preamble.$raw, '.xlsx');
    }

    private function makeValidPdf15WithXrefStream(bool $withObjStm): string
    {
        $pdf = "%PDF-1.5\n";
        $offsets = [];

        if ($withObjStm) {
            $content = "BT /F1 10 Tf 1 0 0 1 50 700 Tm (PDF15-OBJSTM-OK) Tj ET\n";
            $offsets[4] = strlen($pdf);
            $pdf .= '4 0 obj'."\n<< /Length ".strlen($content)." >>\nstream\n{$content}endstream\nendobj\n";

            $obj1 = '<< /Type /Catalog /Pages 2 0 R >>';
            $obj2 = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
            $obj3 = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>';
            $idx = '1 0 2 '.(strlen($obj1) + 1).' 3 '.(strlen($obj1) + strlen($obj2) + 2)."\n";
            $first = strlen($idx);
            $objStmRaw = $idx.$obj1."\n".$obj2."\n".$obj3;
            $objStmCompressed = (string) gzcompress($objStmRaw, 9);

            $offsets[5] = strlen($pdf);
            $pdf .= "5 0 obj\n<< /Type /ObjStm /N 3 /First {$first} /Filter /FlateDecode /Length ".strlen($objStmCompressed)." >>\nstream\n{$objStmCompressed}\nendstream\nendobj\n";

            $xrefId = 6;
            $xrefOffset = strlen($pdf);
            $rows = [
                [0, 0, 0],
                [2, 5, 0],
                [2, 5, 1],
                [2, 5, 2],
                [1, $offsets[4], 0],
                [1, $offsets[5], 0],
                [1, $xrefOffset, 0],
            ];
        } else {
            $content = "BT /F1 10 Tf 1 0 0 1 50 700 Tm (PDF15-XREF-OK) Tj ET\n";
            $objects = [
                1 => '<< /Type /Catalog /Pages 2 0 R >>',
                2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
                3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>',
                4 => '<< /Length '.strlen($content)." >>\nstream\n{$content}endstream",
            ];

            foreach ($objects as $num => $body) {
                $offsets[$num] = strlen($pdf);
                $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
            }

            $xrefId = 5;
            $xrefOffset = strlen($pdf);
            $rows = [
                [0, 0, 0],
                [1, $offsets[1], 0],
                [1, $offsets[2], 0],
                [1, $offsets[3], 0],
                [1, $offsets[4], 0],
                [1, $xrefOffset, 0],
            ];
        }

        // Apply PNG Up (predictor 12 -> row filter byte 2) over 4-byte rows (/W [1 2 1]).
        $encodedRows = '';
        $prev = [0, 0, 0, 0];

        foreach ($rows as [$type, $field2, $field3]) {
            $bytes = [$type & 0xFF, ($field2 >> 8) & 0xFF, $field2 & 0xFF, $field3 & 0xFF];
            $encodedRows .= "\x02";

            for ($i = 0; $i < 4; $i++) {
                $encodedRows .= chr(($bytes[$i] - $prev[$i]) & 0xFF);
            }

            $prev = $bytes;
        }

        $compressedXref = (string) gzcompress($encodedRows, 9);
        $size = count($rows);
        $pdf .= "{$xrefId} 0 obj\n<< /Type /XRef /Size {$size} /Index [0 {$size}] /Root 1 0 R /W [1 2 1] "
            .'/DecodeParms << /Predictor 12 /Columns 4 >> /Filter /FlateDecode /Length '.strlen($compressedXref)." >>\n"
            ."stream\n{$compressedXref}\nendstream\nendobj\nstartxref\n{$xrefOffset}\n%%EOF";

        return $this->writeTempFile($pdf, '.pdf');
    }

    private function makePdfWithOverlappingUncompressedStreams(int $count, int $payloadBytes): string
    {
        $pdf = "%PDF-1.7\n";
        $offsets = [];
        $offsets[1] = strlen($pdf);
        $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $offsets[2] = strlen($pdf);
        $pdf .= "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
        $offsets[3] = strlen($pdf);
        $pdf .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>\nendobj\n";
        $offsets[4] = strlen($pdf);
        $pdf .= "4 0 obj\n<< /Length 0 >>\nstream\nendstream\nendobj\n";

        for ($i = 0; $i < $count; $i++) {
            $id = 5 + $i;
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n<< >>\nstream\n";
        }

        $pdf .= str_repeat('X', $payloadBytes)."\nendstream\nendobj\n";

        $start = strlen($pdf);
        $total = count($offsets) + 1;
        $pdf .= "xref\n0 {$total}\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= "trailer\n<< /Size {$total} /Root 1 0 R >>\nstartxref\n{$start}\n%%EOF";

        return $this->writeTempFile($pdf, '.pdf');
    }

    #[Test]
    public function deleting_an_intermediate_partial_superseding_ledger_restores_predecessor_status_and_active_rows(): void
    {
        $service = app(ImportService::class);
        $supersede = app(SupersedeService::class);
        $activeQuery = app(ActiveDataQuery::class);

        $makeLedger = function (string $from, string $to, array $dates): Import {
            $import = Import::factory()->create([
                'company_id' => $this->company->getKey(),
                'uploaded_by' => $this->accountant->getKey(),
                'report_type' => ReportType::Ledger,
                'status' => ImportStatus::Imported,
                'period_year' => 2026,
                'period_month' => (int) substr($to, 5, 2),
                'period_from' => $from,
                'period_to' => $to,
                'imported_at' => now(),
            ]);

            foreach ($dates as $i => $date) {
                LedgerEntry::query()->create([
                    'import_id' => $import->getKey(),
                    'company_id' => $this->company->getKey(),
                    'account_code' => '703',
                    'entry_date' => $date,
                    'contra_account_code' => '411',
                    'debit' => 0,
                    'credit' => 100.00,
                    'running_balance' => 100.00 * ($i + 1),
                    'row_no' => $i + 1,
                ]);
            }

            return $import;
        };

        // L1 covers Jan-Mar; L2 partially supersedes Jan-Feb; L3 supersedes Mar
        // leaving L1.status = Superseded with superseded_by_id = L3.
        $l1 = $makeLedger('2026-01-01', '2026-03-31', ['2026-01-15', '2026-02-15', '2026-03-15']);
        $l2 = $makeLedger('2026-01-01', '2026-02-28', ['2026-01-20', '2026-02-20']);
        $supersede->apply($l2);

        $l3 = $makeLedger('2026-03-01', '2026-03-31', ['2026-03-20']);
        $supersede->apply($l3);

        $l1->refresh();
        $this->assertSame(ImportStatus::Superseded, $l1->status);
        $this->assertSame($l3->getKey(), $l1->superseded_by_id);
        $this->assertTrue($l2->isNewestInChain());

        // Deleting L2 restores L1's Jan-Feb rows and must flip L1 back to Imported
        // even though L1.superseded_by_id pointed at L3.
        $service->delete($l2);

        $l1->refresh();
        $this->assertSame(ImportStatus::Imported, $l1->status);
        $this->assertNull($l1->superseded_by_id);

        $activeDates = $activeQuery->ledger($this->company)
            ->orderBy('entry_date')
            ->pluck('entry_date')
            ->map(fn ($date): string => $date->toDateString())
            ->all();
        $this->assertSame(['2026-01-15', '2026-02-15', '2026-03-20'], $activeDates);

        // Deleting L3 afterwards must restore L1's Mar row rather than self-superseding it.
        $service->delete($l3);

        $l1->refresh();
        $this->assertSame(ImportStatus::Imported, $l1->status);

        $restoredDates = $activeQuery->ledger($this->company)
            ->orderBy('entry_date')
            ->pluck('entry_date')
            ->map(fn ($date): string => $date->toDateString())
            ->all();
        $this->assertSame(['2026-01-15', '2026-02-15', '2026-03-15'], $restoredDates);
    }

    #[Test]
    public function import_original_filename_strips_control_bytes_and_downloads_cleanly(): void
    {
        $path = ReportFixture::trialBalance();
        $this->tempFiles[] = $path;

        $service = app(ImportService::class);
        $import = $service->store(
            $this->company,
            $this->accountant,
            new UploadedFile($path, "report\x10\x13\x7F.xls", null, null, true),
            2026,
            6,
        );

        $this->assertSame('report.xls', $import->original_filename);

        $published = $service->confirm($service->parse($import));

        // Even if a pre-existing DB row holds ASCII control bytes (0x10 / 0x13),
        // single-file download must sanitise the disposition name instead of throwing 500.
        Import::query()
            ->whereKey($published->getKey())
            ->update(['original_filename' => "legacy\x10\x13report.xls"]);

        $this->actingAs($this->client)
            ->get(route('client.reports.download', [$this->company, $published]))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    #[Test]
    public function sync_accounts_chunks_upserts_under_the_configured_batch_size(): void
    {
        config(['accounting.upload.insert_batch' => 2]);

        $import = Import::factory()->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->accountant->getKey(),
            'report_type' => ReportType::TrialBalance,
            'status' => ImportStatus::Parsed,
            'period_year' => 2026,
            'period_month' => 6,
            'summary' => [
                'blocking' => false,
                'accounts' => [
                    '101' => 'Основен капитал',
                    '401' => 'Доставчици',
                    '411' => 'Клиенти',
                    '503' => 'Разплащателна сметка',
                    '703' => 'Приходи от услуги',
                ],
            ],
        ]);

        $accountUpserts = 0;
        DB::listen(function ($query) use (&$accountUpserts): void {
            if (str_contains($query->sql, 'into `accounts`')) {
                $accountUpserts++;
            }
        });

        app(ImportService::class)->confirm($import);

        $this->assertSame(3, $accountUpserts, '5 accounts with batch size 2 should execute 3 chunked upserts.');
        $this->assertSame(5, Account::query()->where('company_id', $this->company->getKey())->count());
    }

    private function writeTempFile(string $contents, string $suffix): string
    {
        $path = sys_get_temp_dir().'/sec-test-'.bin2hex(random_bytes(8)).$suffix;
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }
}
