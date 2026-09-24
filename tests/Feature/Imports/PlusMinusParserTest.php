<?php

namespace Tests\Feature\Imports;

use App\Enums\ReportType;
use App\Enums\SourceSystem;
use App\Imports\Contracts\ReportParser;
use App\Imports\ParserRegistry;
use App\Imports\Support\ParseResult;
use App\Imports\Support\SpreadsheetReader;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReportFixture;
use Tests\TestCase;

/**
 * The parsers are the part of the system that touches customer data first, so
 * they are tested against files that reproduce the real export structure.
 */
class PlusMinusParserTest extends TestCase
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
    public function it_recognises_a_synthetic_trial_balance(): void
    {
        $result = $this->parse(ReportFixture::trialBalance());

        $this->assertSame(ReportType::TrialBalance, $result['parser']->type());
        $this->assertSame(SourceSystem::PlusMinus, $result['parser']->source());
    }

    #[Test]
    public function it_reads_the_header_block_of_a_trial_balance(): void
    {
        $meta = $this->parse(ReportFixture::trialBalance())['result']->meta;

        $this->assertSame(ReportFixture::COMPANY, $meta->companyName);
        $this->assertSame(ReportFixture::EIK, $meta->eik);
        $this->assertSame('2026-01-01', $meta->periodFrom?->toDateString());
        $this->assertSame('2026-06-30', $meta->periodTo?->toDateString());
        $this->assertSame('EUR', $meta->currency);
    }

    #[Test]
    public function it_detects_a_leva_denominated_report(): void
    {
        $meta = $this->parse(
            ReportFixture::trialBalance(currency: 'Лева (лв.)'),
        )['result']->meta;

        $this->assertSame('BGN', $meta->currency);
    }

    #[Test]
    public function it_reads_every_account_row_and_skips_the_total_row(): void
    {
        $result = $this->parse(ReportFixture::trialBalance())['result'];
        $rows = iterator_to_array($result->rows);

        $this->assertCount(6, $rows);
        $this->assertSame(
            ['101', '401', '411', '503', '602', '703'],
            array_column($rows, 'account_code'),
        );

        $revenue = collect($rows)->firstWhere('account_code', '703');
        $this->assertSame(5000.0, $revenue['turnover_credit']);
        $this->assertSame(0.0, $revenue['turnover_debit']);
    }

    #[Test]
    public function the_parsed_rows_add_up_to_the_printed_total(): void
    {
        $result = $this->parse(ReportFixture::trialBalance())['result'];
        $rows = iterator_to_array($result->rows);

        $debit = round(array_sum(array_column($rows, 'turnover_debit')), 2);
        $credit = round(array_sum(array_column($rows, 'turnover_credit')), 2);

        $printed = $result->totals->get('report');

        $this->assertSame($printed['turnover_debit'], $debit);
        $this->assertSame($printed['turnover_credit'], $credit);
    }

    #[Test]
    public function it_splits_analytic_paths_into_levels(): void
    {
        $result = $this->parse(ReportFixture::analyticalBalance())['result'];
        $rows = iterator_to_array($result->rows);

        $this->assertCount(3, $rows);

        $first = $rows[0];
        $this->assertSame('401', $first['account_code']);
        $this->assertSame(['ДОСТАВЧИЦИ', 'Първи Доставчик ЕООД'], $first['analytic_levels']);
        $this->assertSame('ДОСТАВЧИЦИ', $first['analytic_group']);
        $this->assertSame('Първи Доставчик ЕООД', $first['analytic_name']);
    }

    #[Test]
    public function it_keeps_the_per_account_subtotals_of_an_analytic_report(): void
    {
        $result = $this->parse(ReportFixture::analyticalBalance())['result'];
        iterator_to_array($result->rows);

        $accounts = $result->totals->get('accounts');

        $this->assertSame(800.0, $accounts['401']['turnover_debit']);
        $this->assertSame(1000.0, $accounts['401']['turnover_credit']);
        $this->assertSame(5000.0, $accounts['411']['turnover_debit']);
    }

    #[Test]
    public function it_reads_only_dated_rows_of_the_ledger(): void
    {
        $result = $this->parse(ReportFixture::ledger())['result'];
        $rows = iterator_to_array($result->rows);

        // Four transactions, each appearing in two account blocks; opening,
        // turnover and closing rows carry no date and must not become entries.
        $this->assertCount(8, $rows);

        foreach ($rows as $row) {
            $this->assertNotNull($row['entry_date']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $row['entry_date']);
        }
    }

    #[Test]
    public function it_groups_ledger_rows_under_their_own_account(): void
    {
        $result = $this->parse(ReportFixture::ledger())['result'];
        $rows = collect(iterator_to_array($result->rows));

        $this->assertSame(2, $rows->where('account_code', '401')->count());
        $this->assertSame(2, $rows->where('account_code', '411')->count());
        $this->assertSame(2, $rows->where('account_code', '503')->count());
        $this->assertSame(1, $rows->where('account_code', '602')->count());
        $this->assertSame(1, $rows->where('account_code', '703')->count());

        $this->assertSame(5000.0, round($rows->where('account_code', '703')->sum('credit'), 2));
        $this->assertSame(1000.0, round($rows->where('account_code', '602')->sum('debit'), 2));

        // A balanced ledger: every posting is on both sides exactly once.
        $this->assertSame(
            round($rows->sum('debit'), 2),
            round($rows->sum('credit'), 2),
        );
    }

    #[Test]
    public function it_renders_document_numbers_as_plain_text(): void
    {
        $result = $this->parse(ReportFixture::ledger())['result'];
        $rows = iterator_to_array($result->rows);

        $numbers = array_column($rows, 'doc_number');

        $this->assertContains('1000001234', $numbers);
        $this->assertNotContains('1000001234.0', $numbers);
        $this->assertNotContains('1.0E+9', $numbers);
    }

    #[Test]
    public function it_normalises_contra_account_codes(): void
    {
        $result = $this->parse(ReportFixture::ledger())['result'];
        $rows = collect(iterator_to_array($result->rows));

        $this->assertSame('602', $rows->firstWhere('account_code', '401')['contra_account_code']);
        $this->assertSame('411', $rows->firstWhere('account_code', '703')['contra_account_code']);
        $this->assertSame('703', $rows->firstWhere('account_code', '411')['contra_account_code']);
    }

    #[Test]
    public function it_refuses_a_file_it_does_not_recognise(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'unknown').'.csv';
        file_put_contents($path, "a;b;c\n1;2;3\n");
        $this->files[] = $path;

        $head = SpreadsheetReader::head($path, 30);

        $this->assertNull($this->registry->detect($head));
    }

    /**
     * @return array{parser: ReportParser, result: ParseResult}
     */
    private function parse(string $path): array
    {
        $this->files[] = $path;

        $head = SpreadsheetReader::head($path, 30);
        $parser = $this->registry->detectOrFail($head);
        $grid = SpreadsheetReader::full($path);

        return ['parser' => $parser, 'result' => $parser->parse($grid)];
    }
}
