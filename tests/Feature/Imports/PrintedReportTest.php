<?php

namespace Tests\Feature\Imports;

use App\Enums\ReportType;
use App\Enums\SourceSystem;
use App\Imports\ParserRegistry;
use App\Imports\Support\ParseResult;
use App\Imports\Support\ReportReader;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\PrintedReportFixture;
use Tests\TestCase;

/**
 * Reading a trial balance out of a print-out.
 *
 * What is being tested here is not arithmetic but geometry: a PDF states
 * where every string was placed and nothing about which column it belongs
 * to, so the table has to be rebuilt before a figure can be read at all.
 */
class PrintedReportTest extends TestCase
{
    private ParserRegistry $registry;

    /** @var array<int, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new ParserRegistry;
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_printed_trial_balance_is_recognised(): void
    {
        $path = $this->fixture();
        $parser = $this->registry->detect(ReportReader::head($path, 30));

        $this->assertNotNull($parser);
        $this->assertSame(SourceSystem::Other, $parser->source());
        $this->assertSame(ReportType::TrialBalance, $parser->type());
    }

    #[Test]
    public function the_header_is_read_from_the_print(): void
    {
        $path = $this->fixture();
        $head = ReportReader::head($path, 30);
        $meta = $this->registry->detectOrFail($head)->meta($head);

        $this->assertSame(PrintedReportFixture::COMPANY, $meta->companyName);
        $this->assertSame('2026-02-01', $meta->periodFrom?->toDateString());
        $this->assertSame('2026-04-30', $meta->periodTo?->toDateString());

        // A print-out states no company ID, which the upload checks report so
        // the accountant confirms the company themselves.
        $this->assertNull($meta->eik);
    }

    #[Test]
    public function a_report_that_states_no_currency_takes_it_from_the_period(): void
    {
        $head = ReportReader::head($this->fixture(), 30);
        $meta = $this->registry->detectOrFail($head)->meta($head);

        $this->assertSame('EUR', $meta->currency);
        $this->assertFalse($meta->currencyStated);

        $before = ReportReader::head($this->fixture('01.10.2025', '31.12.2025'), 30);

        $this->assertSame('BGN', $this->registry->detectOrFail($before)->meta($before)->currency);
    }

    #[Test]
    public function every_printed_account_becomes_one_row(): void
    {
        $rows = $this->rows($this->parse());

        $this->assertCount(count(PrintedReportFixture::ACCOUNTS), $rows);
        $this->assertSame(
            array_column(PrintedReportFixture::ACCOUNTS, 0),
            $rows->pluck('account_code')->all(),
        );
    }

    #[Test]
    public function an_account_name_that_wraps_is_put_back_together(): void
    {
        $rows = $this->rows($this->parse());

        $this->assertSame(
            'Основен капитал, изискващ регистрация',
            $rows->firstWhere('account_code', '101')['account_name'],
        );
        $this->assertSame(
            'Разплащателна сметка в основна валута',
            $rows->firstWhere('account_code', '503')['account_name'],
        );
    }

    #[Test]
    public function the_analytic_level_stays_part_of_the_account_code(): void
    {
        $rows = $this->rows($this->parse());

        // 401/1 and 401/2 are two accounts. Reducing both to 401 would make
        // one of them overwrite the other wherever figures are keyed by code.
        $this->assertNotNull($rows->firstWhere('account_code', '401/1'));
        $this->assertNotNull($rows->firstWhere('account_code', '453/9'));
    }

    #[Test]
    public function right_aligned_amounts_land_in_the_right_columns(): void
    {
        $row = $this->rows($this->parse())->firstWhere('account_code', '411/1');

        // Widening from 500.00 to 6 000.00 moves a right-aligned figure's
        // start by a third of the column, which is what makes a print-out
        // impossible to read column by column.
        $this->assertSame(500.0, $row['opening_debit']);
        $this->assertSame(0.0, $row['opening_credit']);
        $this->assertSame(6000.0, $row['turnover_debit']);
        $this->assertSame(4500.0, $row['turnover_credit']);
        $this->assertSame(2000.0, $row['closing_debit']);
        $this->assertSame(0.0, $row['closing_credit']);
    }

    #[Test]
    public function the_rows_add_up_to_the_total_the_report_prints(): void
    {
        $result = $this->parse();
        $reported = $result->totals->get('report');

        $this->assertNotNull($reported);

        $columns = [
            'opening_debit', 'opening_credit',
            'turnover_debit', 'turnover_credit',
            'closing_debit', 'closing_credit',
        ];

        foreach ($columns as $index => $column) {
            $this->assertSame(
                (float) PrintedReportFixture::TOTALS[$index],
                $reported[$column],
                "The report's own {$column} total was misread.",
            );
            $this->assertSame(
                (float) PrintedReportFixture::TOTALS[$index],
                round($this->rows($result)->sum($column), 2),
                "The parsed rows do not add up to the printed {$column} total.",
            );
        }
    }

    #[Test]
    public function page_furniture_is_not_mistaken_for_data(): void
    {
        // The fixture prints a page number on each page and leaves room for
        // two signatures. Both look like a line of a table.
        $rows = $this->rows($this->parse());

        $this->assertNull($rows->firstWhere('account_name', 'Управител: ......................'));
        $this->assertSame(
            count(PrintedReportFixture::ACCOUNTS),
            $rows->count(),
        );
    }

    #[Test]
    public function the_page_break_does_not_interrupt_an_account(): void
    {
        // Break the page in the middle of the accounts and nothing may change.
        $early = $this->rows($this->parse($this->fixture(accountsOnFirstPage: 2)));
        $late = $this->rows($this->parse($this->fixture(accountsOnFirstPage: 7)));

        $this->assertEquals($early->all(), $late->all());
    }

    #[Test]
    public function a_pdf_with_no_text_says_so(): void
    {
        $path = PrintedReportFixture::withoutText();
        $this->files[] = $path;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(__('imports.errors.pdf_without_text'));

        ReportReader::full($path);
    }

    #[Test]
    public function a_file_that_is_not_a_pdf_still_goes_to_the_spreadsheet_reader(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'not-a-pdf').'.csv';
        file_put_contents($path, "Номер;Име\n401;Доставчици\n");
        $this->files[] = $path;

        $this->assertNull($this->registry->detect(ReportReader::head($path, 30)));
    }

    private function fixture(
        string $from = '01.02.2026',
        string $to = '30.04.2026',
        int $accountsOnFirstPage = 5,
    ): string {
        $path = PrintedReportFixture::trialBalance($from, $to, $accountsOnFirstPage);
        $this->files[] = $path;

        return $path;
    }

    private function parse(?string $path = null): ParseResult
    {
        $path ??= $this->fixture();
        $parser = $this->registry->detectOrFail(ReportReader::head($path, 30));

        return $parser->parse(ReportReader::full($path));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(ParseResult $result): Collection
    {
        return collect($result->rows);
    }
}
