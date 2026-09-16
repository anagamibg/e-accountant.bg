<?php

namespace App\Imports\Support;

use App\Imports\Exceptions\ImportException;
use DOMDocument;
use DOMElement;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\BaseReader;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Reader\Html as HtmlReader;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\Security\XmlScanner;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;
use ZipArchive;

/**
 * Loads a spreadsheet file into a Grid.
 *
 * Handles only the formats the accounting packages actually produce: BIFF .xls,
 * .xlsx, HTML tables saved with an .xls extension, and Windows-1251 CSV.
 * Other PhpSpreadsheet readers (Xml, Ods, Slk, Gnumeric) are never invoked so
 * uploaded files cannot trigger full-file XML probing.
 *
 * HTML-as-.xls tables are extracted directly through a bounded DOMDocument
 * table reader after XmlScanner normalisation rather than PhpSpreadsheet's
 * Reader\Html, which ignores RowRangeFilter, setReadDataOnly(), and
 * setMaxLength(), expands arbitrary rowspan/colspan attributes, turns non-table
 * tags into cells, and probes local filesystem paths via <img>.
 */
final class SpreadsheetReader
{
    private const OLE2_MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    private const MAX_WORKSHEETS = 100;

    private const MAX_HTML_SPAN_PRODUCT = 10_000;

    private const MAX_HTML_TOTAL_AREA = 50_000;

    private const MAX_HTML_CELLS = 500_000;

    private const SYNC_MAX_HTML_BYTES = 512 * 1024;

    /**
     * Cheap pre-flight check run before parsing or queuing a spreadsheet.
     *
     * Inspects ZIP central directories (including preamble-prefixed polyglots)
     * and OLE2 Compound File Binary headers before PhpSpreadsheet opens them.
     */
    public static function validateContainer(string $path, ?int $maxZipBytes = null): void
    {
        if (! is_file($path)) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        $header = (string) file_get_contents($path, false, null, 0, 8);
        $signature4 = substr($header, 0, 4);
        $hasZipSignature = $signature4 === "PK\x03\x04" || $signature4 === "PK\x05\x06";

        if ($hasZipSignature || self::opensAsZip($path)) {
            self::assertZipWithinLimits($path, $maxZipBytes ?? self::maxUncompressedBytes());

            // Legitimate .xlsx archives always begin with a ZIP local header or
            // empty-archive EOCD; a leading preamble signals a polyglot file.
            if (! $hasZipSignature) {
                throw new ImportException(__('imports.errors.file_unreadable'));
            }

            return;
        }

        if ($header === self::OLE2_MAGIC) {
            self::assertOle2HeaderWithinLimits($path);
        }
    }

    /**
     * Reports whether a file fits inside the synchronous web-worker budget.
     *
     * ZIP workbooks whose uncompressed XML lies between sync_max_uncompressed_bytes
     * and max_uncompressed_bytes — and larger HTML-as-.xls tables — defer to
     * ParseImportJob (1 GB CLI worker) rather than running inside the 512 MB
     * web worker.
     */
    public static function fitsSyncBudget(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        $signature = (string) file_get_contents($path, false, null, 0, 4);
        $hasZipSignature = $signature === "PK\x03\x04" || $signature === "PK\x05\x06";

        if ($hasZipSignature || self::opensAsZip($path)) {
            try {
                self::assertZipWithinLimits($path, self::syncMaxUncompressedBytes());

                return true;
            } catch (ImportException) {
                return false;
            }
        }

        if (self::looksLikeHtmlTable($path)) {
            $size = filesize($path);

            return $size !== false && $size <= min(self::SYNC_MAX_HTML_BYTES, self::syncMaxUncompressedBytes());
        }

        return true;
    }

    /**
     * Reads only the first rows of a file — cheap enough to run inline during
     * an upload so the accountant gets immediate feedback.
     */
    public static function head(string $path, int $rows = 30): Grid
    {
        return self::read(
            $path,
            maxRows: max(1, $rows),
            maxColumns: self::maxColumns(),
            maxUncompressedBytes: self::syncMaxUncompressedBytes(),
        );
    }

    /** Reads the whole first worksheet within configured row and column bounds. */
    public static function full(string $path): Grid
    {
        return self::read(
            $path,
            maxRows: self::maxRows(),
            maxColumns: self::maxColumns(),
            maxUncompressedBytes: self::maxUncompressedBytes(),
        );
    }

    private static function read(string $path, int $maxRows, int $maxColumns, int $maxUncompressedBytes): Grid
    {
        self::validateContainer($path, $maxUncompressedBytes);

        $header = (string) file_get_contents($path, false, null, 0, 8);
        $signature4 = substr($header, 0, 4);

        if (
            $signature4 !== "PK\x03\x04"
            && $signature4 !== "PK\x05\x06"
            && $header !== self::OLE2_MAGIC
            && self::looksLikeHtmlTable($path)
        ) {
            return self::readHtml($path, $maxRows, $maxColumns, $maxUncompressedBytes);
        }

        try {
            $reader = self::readerFor($path, $header);
            $reader->setReadDataOnly(true);

            if ($reader instanceof BaseReader) {
                $reader->setReadEmptyCells(false);
                $reader->setIgnoreRowsWithNoCells(true);
                $reader->setMaxLength($maxUncompressedBytes);
                self::restrictToFirstSheet($reader, $path);
            }

            $reader->setReadFilter(new RowRangeFilter(1, $maxRows, $maxColumns));

            $spreadsheet = $reader->load($path);
        } catch (ImportException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new ImportException(__('imports.errors.file_unreadable'), 0, $exception);
        }

        try {
            if ($spreadsheet->getSheetCount() === 0) {
                return new Grid([]);
            }

            $sheet = $spreadsheet->getSheet(0);

            return new Grid(self::toArray($sheet, $maxRows, $maxColumns));
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * Dispatches strictly by container signature so OLE2 files never invoke
     * Xlsx::canRead() (and its unbounded OLE::read() / decryptToTemporaryFile())
     * and unsupported formats (Xml, Ods, Slk, Gnumeric) are never probed.
     */
    private static function readerFor(string $path, string $header): IReader
    {
        $signature4 = substr($header, 0, 4);

        if ($signature4 === "PK\x03\x04" || $signature4 === "PK\x05\x06") {
            return IOFactory::createReaderForFile($path, [IOFactory::READER_XLSX]);
        }

        if ($header === self::OLE2_MAGIC) {
            return IOFactory::createReaderForFile($path, [IOFactory::READER_XLS]);
        }

        $csv = IOFactory::createReader(IOFactory::READER_CSV);

        if ($csv instanceof CsvReader) {
            // Bulgarian exports are usually Windows-1251 with a semicolon.
            $csv->setInputEncoding(CsvReader::guessEncoding($path));
            $csv->setDelimiter(self::guessDelimiter($path));
        }

        return $csv;
    }

    /**
     * Distinguishes real HTML-as-.xls accounting exports (e.g. Микроинвест,
     * including UTF-16 BOM or leading <?xml ...?>) from CSV/HTML polyglots
     * and SpreadsheetML XML workbooks.
     */
    private static function looksLikeHtmlTable(string $path): bool
    {
        $sample = (string) file_get_contents($path, false, null, 0, 4096);

        if (str_starts_with($sample, "\xEF\xBB\xBF")) {
            $sample = substr($sample, 3);
        } elseif (str_starts_with($sample, "\xFF\xFE")) {
            $sample = (string) mb_convert_encoding(substr($sample, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($sample, "\xFE\xFF")) {
            $sample = (string) mb_convert_encoding(substr($sample, 2), 'UTF-8', 'UTF-16BE');
        }

        $sample = ltrim($sample);

        // Skip optional XML declaration (XHTML-as-.xls) and leading comments;
        // SpreadsheetML (<Workbook>) still fails the HTML tag match below.
        while (true) {
            if (str_starts_with($sample, '<!--')) {
                $end = strpos($sample, '-->');

                if ($end === false) {
                    return false;
                }

                $sample = ltrim(substr($sample, $end + 3));

                continue;
            }

            if (stripos($sample, '<?xml') === 0) {
                $end = strpos($sample, '?>');

                if ($end === false) {
                    return false;
                }

                $sample = ltrim(substr($sample, $end + 2));

                continue;
            }

            break;
        }

        return preg_match('/^(?:<!doctype\s+html\b|<html\b|<head\b|<meta\b|<body\b|<table\b|<style\b)/i', $sample) === 1;
    }

    /**
     * Extracts table rows from an HTML-as-.xls file via XmlScanner + DOMDocument
     * with strict row, column, cell, and rowspan/colspan bounds enforced on the
     * actual parsed DOM (eliminating regex/DOM parser differentials, charset
     * transcoding bypasses, non-table tag amplification, and <img> file probes).
     */
    private static function readHtml(string $path, int $maxRows, int $maxColumns, int $maxUncompressedBytes): Grid
    {
        $size = filesize($path);
        $maxHtmlBytes = min(self::maxHtmlBytes(), $maxUncompressedBytes);

        if ($size === false) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        if ($size > $maxHtmlBytes) {
            throw new ImportException(__('imports.errors.file_too_large'));
        }

        try {
            $scanner = XmlScanner::getInstance(new HtmlReader);
            $scanned = $scanner->scanFile($path);
        } catch (Throwable $exception) {
            throw new ImportException(__('imports.errors.file_unreadable'), 0, $exception);
        }

        if (strlen($scanned) > $maxHtmlBytes) {
            throw new ImportException(__('imports.errors.file_too_large'));
        }

        // Convert legacy Windows-1251 HTML-as-.xls files that carry no encoding="..." attribute.
        if (! mb_check_encoding($scanned, 'UTF-8')) {
            $scanned = (string) mb_convert_encoding($scanned, 'UTF-8', 'Windows-1251');
        }

        // Prepend a UTF-8 XML encoding hint so libxml2's HTML parser ignores
        // any conflicting <meta charset> tag now that $scanned is UTF-8.
        $utf8Html = '<?xml encoding="UTF-8">'.$scanned;

        $previousErrors = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument;
            $loaded = $dom->loadHTML($utf8Html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousErrors);
        }

        if (! $loaded) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        $tables = $dom->getElementsByTagName('table');

        if ($tables->length === 0) {
            return new Grid([]);
        }

        $allTr = $dom->getElementsByTagName('tr');

        if ($allTr->length > self::maxRows()) {
            throw new ImportException(__('imports.errors.file_too_large'));
        }

        $totalCells = $dom->getElementsByTagName('td')->length + $dom->getElementsByTagName('th')->length;

        if ($totalCells > min(self::MAX_HTML_CELLS, self::maxRows() * self::maxColumns())) {
            throw new ImportException(__('imports.errors.file_too_large'));
        }

        $maxSpan = self::maxHtmlSpan();
        $totalMergedArea = 0;
        /** @var array<int, array<int, string|null>> $rows */
        $rows = [];
        /** @var array<int, array<int, true>> $occupied */
        $occupied = [];
        $rowIndex = 0;

        foreach ($allTr as $tr) {
            $colIndex = 0;
            /** @var array<int, string> $sparse */
            $sparse = [];

            foreach ($tr->childNodes as $child) {
                if (! ($child instanceof DOMElement)) {
                    continue;
                }

                $tag = strtolower($child->tagName);

                if ($tag !== 'td' && $tag !== 'th') {
                    continue;
                }

                $rowspan = self::parseDomSpan($child->getAttribute('rowspan'), $maxSpan);
                $colspan = self::parseDomSpan($child->getAttribute('colspan'), $maxSpan);

                if ($rowspan > $maxSpan || $colspan > $maxSpan) {
                    throw new ImportException(__('imports.errors.file_too_large'));
                }

                $area = $rowspan * $colspan;

                if ($area > self::MAX_HTML_SPAN_PRODUCT) {
                    throw new ImportException(__('imports.errors.file_too_large'));
                }

                if ($rowspan > 1 || $colspan > 1) {
                    $totalMergedArea += $area;

                    if ($totalMergedArea > self::MAX_HTML_TOTAL_AREA) {
                        throw new ImportException(__('imports.errors.file_too_large'));
                    }
                }

                if ($rowIndex >= $maxRows) {
                    continue;
                }

                while (isset($occupied[$rowIndex][$colIndex]) && $colIndex < $maxColumns) {
                    $colIndex++;
                }

                if ($colIndex < $maxColumns) {
                    $text = self::normaliseHtmlCellText($child->textContent);

                    if ($text !== null) {
                        $sparse[$colIndex] = $text;
                    }

                    if ($rowspan > 1 || $colspan > 1) {
                        $endRow = min($maxRows - 1, $rowIndex + $rowspan - 1);
                        $endCol = min($maxColumns - 1, $colIndex + $colspan - 1);

                        for ($r = $rowIndex; $r <= $endRow; $r++) {
                            for ($c = $colIndex; $c <= $endCol; $c++) {
                                $occupied[$r][$c] = true;
                            }
                        }
                    }
                }

                $colIndex += $colspan;
            }

            unset($occupied[$rowIndex]);

            if ($rowIndex < $maxRows) {
                if ($sparse === []) {
                    $rows[] = [];
                } else {
                    $width = max(array_keys($sparse)) + 1;
                    $cells = [];

                    for ($c = 0; $c < $width; $c++) {
                        $cells[] = $sparse[$c] ?? null;
                    }

                    $rows[] = $cells;
                }
            }

            $rowIndex++;
        }

        // Trim trailing empty rows to match toArray() semantics.
        while ($rows !== [] && end($rows) === []) {
            array_pop($rows);
        }

        return new Grid($rows);
    }

    private static function parseDomSpan(string $attribute, int $maxSpan): int
    {
        $trimmed = trim($attribute);

        if ($trimmed === '') {
            return 1;
        }

        if (preg_match('/^[+-]?(\d+)/', $trimmed, $match) !== 1 || str_starts_with($trimmed, '-')) {
            return 1;
        }

        $digits = ltrim($match[1], '0');

        if ($digits === '') {
            return 1;
        }

        if (strlen($digits) > 9) {
            return $maxSpan + 1;
        }

        return max(1, (int) $digits);
    }

    private static function normaliseHtmlCellText(string $text): ?string
    {
        $cleaned = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        $cleaned = trim($cleaned ?? $text);

        return $cleaned === '' ? null : $cleaned;
    }

    /**
     * Validates an OLE2 Compound File Binary header against the physical file
     * size before PhpSpreadsheet's OLERead::read() allocates sector arrays.
     */
    private static function assertOle2HeaderWithinLimits(string $path): void
    {
        $fileSize = filesize($path);

        if ($fileSize === false || $fileSize < 512) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        $header = file_get_contents($path, false, null, 0, 512);

        if ($header === false || strlen($header) < 512) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        $fields = unpack('vsectorShift/vminiSectorShift', substr($header, 30, 4));
        $counts = unpack('VnumFatSectors', substr($header, 44, 4));
        $extra = unpack('VnumMiniFatSectors', substr($header, 64, 4));
        $difat = unpack('VnumDifatSectors', substr($header, 72, 4));

        if ($fields === false || $counts === false || $extra === false || $difat === false) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        $sectorShift = (int) $fields['sectorShift'];
        $miniSectorShift = (int) $fields['miniSectorShift'];

        if (($sectorShift !== 9 && $sectorShift !== 12) || $miniSectorShift !== 6) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        $sectorSize = 1 << $sectorShift;
        $maxSectors = intdiv($fileSize + $sectorSize - 1, $sectorSize) + 1;

        $numFatSectors = (int) $counts['numFatSectors'];
        $numMiniFatSectors = (int) $extra['numMiniFatSectors'];
        $numDifatSectors = (int) $difat['numDifatSectors'];

        if (
            $numFatSectors < 1
            || $numFatSectors > $maxSectors
            || $numMiniFatSectors > $maxSectors
            || $numDifatSectors > $maxSectors
        ) {
            throw new ImportException(__('imports.errors.file_too_large'));
        }
    }

    /**
     * Limits multi-sheet workbook readers to sheet 0 and rejects worksheet-name
     * aliasing bombs (duplicate or PHP-loosely-equal names like "0" / "00" /
     * "0e0" that cause PhpSpreadsheet's non-strict in_array() check to load the
     * same worksheet XML hundreds of times).
     */
    private static function restrictToFirstSheet(BaseReader $reader, string $path): void
    {
        if (! ($reader instanceof XlsxReader) && ! ($reader instanceof XlsReader)) {
            return;
        }

        $names = $reader->listWorksheetNames($path);

        if (count($names) > self::MAX_WORKSHEETS) {
            throw new ImportException(__('imports.errors.file_too_large'));
        }

        if ($names === []) {
            return;
        }

        $first = $names[0];
        $matching = 0;

        foreach ($names as $name) {
            // Mirror PhpSpreadsheet's non-strict in_array() comparison so
            // loosely equal sheet names ("0", "00", "0.0") cannot multiply loads.
            if ($name == $first) {
                $matching++;
            }
        }

        if ($matching > 1) {
            throw new ImportException(__('imports.errors.file_too_large'));
        }

        $reader->setLoadSheetsOnly([$first]);
    }

    private static function opensAsZip(string $path): bool
    {
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::RDONLY);

        if ($opened !== true) {
            return false;
        }

        $zip->close();

        return true;
    }

    private static function assertZipWithinLimits(string $path, int $maxBytes): void
    {
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::RDONLY);

        if ($opened !== true) {
            throw new ImportException(__('imports.errors.file_unreadable'));
        }

        try {
            $maxEntries = self::maxZipEntries();

            if ($zip->numFiles > $maxEntries) {
                throw new ImportException(__('imports.errors.file_too_large'));
            }

            $totalUncompressed = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);

                if ($stat === false) {
                    throw new ImportException(__('imports.errors.file_unreadable'));
                }

                $memberSize = (int) $stat['size'];

                if ($memberSize < 0 || $memberSize > $maxBytes) {
                    throw new ImportException(__('imports.errors.file_too_large'));
                }

                $totalUncompressed += $memberSize;

                if ($totalUncompressed > $maxBytes) {
                    throw new ImportException(__('imports.errors.file_too_large'));
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function guessDelimiter(string $path): string
    {
        $sample = (string) file_get_contents($path, false, null, 0, 4096);

        $counts = [
            ';' => substr_count($sample, ';'),
            ',' => substr_count($sample, ','),
            "\t" => substr_count($sample, "\t"),
        ];

        arsort($counts);

        return (string) array_key_first($counts);
    }

    /**
     * Materialises only populated cells within the row/column ceiling.
     *
     * PhpSpreadsheet's RowIterator and RowCellIterator walk every integer index
     * up to getHighestRow() x getHighestColumn() even with
     * setIterateOnlyExistingCells(true), so a single sparse cell at XFD1048576
     * would still burn billions of loop iterations. Iterating the cell
     * collection's existing coordinates directly is strictly O(existing cells)
     * while preserving interior null gaps and exact zero-based row indices.
     *
     * @return array<int, array<int, mixed>>
     */
    private static function toArray(Worksheet $sheet, int $maxRows, int $maxColumns): array
    {
        $collection = $sheet->getCellCollection();
        /** @var array<int, array<int, mixed>> $byRow */
        $byRow = [];
        $highestRow = 0;

        foreach ($collection->getSortedCoordinates() as $coordinate) {
            [$columnAddress, $rowNumber] = Coordinate::coordinateFromString($coordinate);
            $row = (int) $rowNumber;
            $column = Coordinate::columnIndexFromString($columnAddress) - 1;

            if ($row < 1 || $row > $maxRows || $column < 0 || $column >= $maxColumns) {
                continue;
            }

            $value = $collection->get($coordinate)?->getValue();

            if ($value === null || $value === '') {
                continue;
            }

            $byRow[$row][$column] = $value;
            $highestRow = max($highestRow, $row);
        }

        if ($highestRow === 0) {
            return [];
        }

        $rows = [];

        for ($row = 1; $row <= $highestRow; $row++) {
            $sparse = $byRow[$row] ?? [];

            if ($sparse === []) {
                $rows[] = [];

                continue;
            }

            $width = max(array_keys($sparse)) + 1;
            $cells = [];

            for ($col = 0; $col < $width; $col++) {
                $cells[] = $sparse[$col] ?? null;
            }

            $rows[] = $cells;
        }

        return $rows;
    }

    private static function maxRows(): int
    {
        return max(1, (int) config('accounting.upload.max_rows', 100_000));
    }

    private static function maxColumns(): int
    {
        return max(1, (int) config('accounting.upload.max_columns', 64));
    }

    private static function maxUncompressedBytes(): int
    {
        return max(1024, (int) config('accounting.upload.max_uncompressed_bytes', 64 * 1024 * 1024));
    }

    private static function syncMaxUncompressedBytes(): int
    {
        $sync = max(1024, (int) config('accounting.upload.sync_max_uncompressed_bytes', 6 * 1024 * 1024));

        return min($sync, self::maxUncompressedBytes());
    }

    private static function maxZipEntries(): int
    {
        return max(1, (int) config('accounting.upload.max_zip_entries', 500));
    }

    private static function maxHtmlBytes(): int
    {
        return max(1024, (int) config('accounting.upload.html_max_bytes', 16 * 1024 * 1024));
    }

    private static function maxHtmlSpan(): int
    {
        return max(1, (int) config('accounting.upload.html_max_span', 1_000));
    }
}
