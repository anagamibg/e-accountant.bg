<?php

namespace Tests\Support;

/**
 * Builds a synthetic PDF trial balance for the printed-report parser tests.
 *
 * The fixture is a PDF written by hand rather than a copy of a customer's
 * file, and it reproduces the properties that make a print-out hard to read
 * rather than just its words:
 *
 *  - every string is placed on its own, so the columns exist only as
 *    coordinates;
 *  - amounts are right-aligned, so a column cannot be found from where its
 *    text begins;
 *  - the baselines of one printed line differ slightly, as a report writer
 *    leaves them;
 *  - long account names wrap onto lines that carry nothing else;
 *  - accounts are printed with their analytic level attached (401/1);
 *  - the rows are split over two pages, each with a page number, and the last
 *    page ends with a total and space for signatures.
 *
 * Text is stored as single bytes with a ToUnicode map, which is how a report
 * writer embeds a subset of a Cyrillic font.
 *
 * The figures are one quarter of a small company's books and balance on all
 * three pairs of columns, so the parser can be held to the report's own total:
 *
 *   opening    503 Dr 800, 411 Dr 500, 101 Cr 1300
 *   31.01      invoice a customer 6 000, of which 1 000 is VAT
 *   15.02      the customer pays 4 500
 *   10.03      a supplier invoices 1 200, of which 200 is VAT
 *   12.04      pay the supplier 800
 *   30.04      net the VAT accounts by 200
 */
class PrintedReportFixture
{
    public const COMPANY = 'ПЕЧАТНИЦА ТЕСТ ЕООД';

    /**
     * One row per account: code, name, then the six amounts in printed order.
     *
     * @var array<int, array{string, string, float, float, float, float, float, float}>
     */
    public const ACCOUNTS = [
        ['101', 'Основен капитал, изискващ регистрация', 0, 1300, 0, 0, 0, 1300],
        ['401/1', 'Доставчици в основна валута', 0, 0, 800, 1200, 0, 400],
        ['411/1', 'Клиенти в основна валута', 500, 0, 6000, 4500, 2000, 0],
        ['453/1', 'ДДС Покупки', 0, 0, 200, 200, 0, 0],
        ['453/9', 'ДДС за Внасяне', 0, 0, 200, 1000, 0, 800],
        ['503', 'Разплащателна сметка в основна валута', 800, 0, 4500, 800, 4500, 0],
        ['602/4', 'Разходи за външни услуги', 0, 0, 1000, 0, 1000, 0],
        ['703', 'Приходи от продажба на услуги', 0, 0, 0, 5000, 0, 5000],
    ];

    /** The figures the report prints on its own "Общо:" line. */
    public const TOTALS = [1300, 1300, 12700, 12700, 7500, 7500];

    /** Right edge of each amount column, as the report writer aligns them. */
    private const AMOUNT_EDGES = [272, 330, 400, 462, 528, 590];

    private const CODE_X = 56.0;

    private const NAME_X = 102.0;

    /** Points per character, close enough for the fixture to look aligned. */
    private const CHAR_WIDTH = 4.0;

    /**
     * Writes the report and returns its path.
     *
     * @param  int  $accountsOnFirstPage  where to break the page
     */
    public static function trialBalance(
        string $from = '01.02.2026',
        string $to = '30.04.2026',
        int $accountsOnFirstPage = 5,
    ): string {
        $pages = [self::heading($from, $to)];
        $line = 709.0;

        foreach (self::ACCOUNTS as $index => $account) {
            [$code, $name] = $account;
            $amounts = array_slice($account, 2);

            if ($index === $accountsOnFirstPage) {
                $pages[count($pages) - 1][] = [555.0, 88.0, '1'];
                $pages[] = [];
                $line = 789.0;
            }

            $page = count($pages) - 1;
            $wrapped = self::wrap($name);

            $pages[$page][] = [self::CODE_X, $line + 0.3, $code];
            $pages[$page][] = [self::NAME_X, $line - 0.4, array_shift($wrapped)];

            foreach ($amounts as $column => $amount) {
                $pages[$page][] = [
                    self::amountX((float) $amount, $column),
                    // A report writer nudges each column's baseline, so the
                    // same printed line arrives spread over about a point.
                    $line - (($column % 3) * 0.3),
                    self::money((float) $amount),
                ];
            }

            $line -= 12.0;

            foreach ($wrapped as $rest) {
                $pages[$page][] = [self::NAME_X, $line, $rest];
                $line -= 12.0;
            }
        }

        $page = count($pages) - 1;
        $pages[$page][] = [174.0, $line - 12.0, 'Общо:'];

        foreach (self::TOTALS as $column => $amount) {
            $pages[$page][] = [self::amountX((float) $amount, $column), $line - 12.0, self::money((float) $amount)];
        }

        $pages[$page][] = [60.0, $line - 60.0, 'Управител: ......................'];
        $pages[$page][] = [300.0, $line - 60.0, 'Главен счетоводител: ......................'];
        $pages[$page][] = [555.0, 88.0, (string) ($page + 1)];

        return self::write($pages);
    }

    /** A PDF with no text at all, as a scanned report would be. */
    public static function withoutText(): string
    {
        return self::write([[]]);
    }

    /**
     * @return array<int, array{float, float, string}>
     */
    private static function heading(string $from, string $to): array
    {
        return [
            [184.5, 783.3, 'Оборотна ведомост на '.self::COMPANY],
            [255.45, 768.3, "от {$from} до {$to}"],
            [114.0, 736.5, 'Сметка'],
            [238.0, 736.6, 'Начални салда'],
            [379.0, 736.7, 'Обороти'],
            [497.0, 736.7, 'Крайни салда'],
            [62.85, 723.0, 'Номер'],
            [142.5, 722.9, 'Име'],
            [224.65, 723.0, 'Дебит'],
            [286.55, 723.0, 'Кредит'],
            [352.6, 723.0, 'Дебит'],
            [414.35, 723.0, 'Кредит'],
            [480.4, 723.0, 'Дебит'],
            [542.2, 723.0, 'Кредит'],
        ];
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, '.', ' ');
    }

    private static function amountX(float $amount, int $column): float
    {
        return self::AMOUNT_EDGES[$column] - mb_strlen(self::money($amount)) * self::CHAR_WIDTH;
    }

    /**
     * @return array<int, string>
     */
    private static function wrap(string $name): array
    {
        $lines = explode("\n", wordwrap($name, 18));

        return $lines === [] ? [''] : $lines;
    }

    /**
     * Assembles the PDF.
     *
     * @param  array<int, array<int, array{float, float, string}>>  $pages
     */
    private static function write(array $pages): string
    {
        $codes = self::encoding($pages);
        $objects = [];

        $fontObject = 3 + count($pages) * 2;
        $kids = [];

        foreach ($pages as $index => $strings) {
            $pageObject = 3 + $index * 2;
            $contentObject = $pageObject + 1;
            $kids[] = "{$pageObject} 0 R";

            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                ."/Resources << /Font << /F1 {$fontObject} 0 R >> >> /Contents {$contentObject} 0 R >>";

            $content = '';

            foreach ($strings as [$x, $y, $text]) {
                $hex = '';

                foreach (self::characters($text) as $character) {
                    $hex .= sprintf('%02X', $codes[$character]);
                }

                $content .= sprintf("BT /F1 8 Tf 1 0 0 1 %.2f %.2f Tm <%s> Tj ET\n", $x, $y, $hex);
            }

            $objects[$contentObject] = '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($pages).' >>';
        $objects[$fontObject] = '<< /Type /Font /Subtype /TrueType /BaseFont /Tahoma /FirstChar 0 '
            .'/LastChar 255 /Encoding /WinAnsiEncoding /ToUnicode '.($fontObject + 1).' 0 R >>';
        $objects[$fontObject + 1] = self::toUnicode($codes);

        return self::serialise($objects);
    }

    /**
     * A byte for every character the report uses.
     *
     * @param  array<int, array<int, array{float, float, string}>>  $pages
     * @return array<string, int>
     */
    private static function encoding(array $pages): array
    {
        $codes = [];
        $next = 0x21;

        foreach ($pages as $strings) {
            foreach ($strings as [, , $text]) {
                foreach (self::characters($text) as $character) {
                    $codes[$character] ??= $next++;
                }
            }
        }

        return $codes;
    }

    /**
     * @return array<int, string>
     */
    private static function characters(string $text): array
    {
        return preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The map from those bytes back to Unicode, as an embedded subset needs.
     *
     * @param  array<string, int>  $codes
     */
    private static function toUnicode(array $codes): string
    {
        $entries = [];

        foreach ($codes as $character => $code) {
            $utf16 = bin2hex((string) mb_convert_encoding($character, 'UTF-16BE', 'UTF-8'));
            $entries[] = sprintf('<%02X> <%s>', $code, strtoupper($utf16));
        }

        $body = '';

        // A CMap may map at most 100 characters per block.
        foreach (array_chunk($entries, 100) as $chunk) {
            $body .= count($chunk)." beginbfchar\n".implode("\n", $chunk)."\nendbfchar\n";
        }

        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            ."/CMapName /Fixture def\n/CMapType 2 def\n"
            ."1 begincodespacerange\n<00> <FF>\nendcodespacerange\n"
            .$body
            ."endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";

        return '<< /Length '.strlen($cmap)." >>\nstream\n".$cmap."\nendstream";
    }

    /**
     * @param  array<int, string>  $objects
     */
    private static function serialise(array $objects): string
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

        $path = tempnam(sys_get_temp_dir(), 'fixture-printed-').'.pdf';
        file_put_contents($path, $pdf);

        return $path;
    }
}
