<?php

namespace App\Imports\Support;

use App\Imports\Exceptions\ImportException;
use App\Imports\Exceptions\PdfLimitException;
use App\Imports\Support\Pdf\BoundedPdfParser;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\PDFObject;
use Throwable;

/**
 * Loads a PDF report into a Grid by rebuilding the printed table.
 *
 * Accounting packages that print through a report writer often give the
 * accountant a PDF and nothing else. A PDF has no cells: it has strings, each
 * placed at a coordinate. Rebuilding the table therefore happens in three
 * steps, and each one relies on a property of printed reports rather than on
 * anything specific to one program:
 *
 *  1. Strings whose baselines are within a few points of each other are on
 *     the same printed line. They are not identical: a report writer nudges
 *     each column's baseline slightly, so the same row arrives with y values
 *     spread over about a point.
 *  2. Strings placed by the same text operator are one cell — that is how a
 *     wrapped column name arrives as several words at one coordinate.
 *  3. Columns are learned from the shape most lines have. Numbers are printed
 *     right-aligned, so a column cannot be recognised from where its text
 *     starts; but the data rows outnumber the title, the column heads and the
 *     total row many times over, so the x range each column occupies can be
 *     measured from them and every other line assigned to the nearest.
 *
 * The result is a rectangular Grid, which is what the rest of the import
 * pipeline already works with, so a parser does not care whether the report
 * arrived as a spreadsheet or as a print-out.
 */
final class PdfReader
{
    /** Baselines this far apart in points still belong to one printed line. */
    private const LINE_TOLERANCE = 3.0;

    /** Strings this close together were placed by the same operator. */
    private const CELL_TOLERANCE = 0.05;

    public static function looksLikePdf(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        return file_get_contents($path, false, null, 0, 5) === '%PDF-';
    }

    /**
     * Cheap pre-flight check run before parsing or queuing a PDF.
     */
    public static function validateContainer(string $path): void
    {
        if (! self::looksLikePdf($path)) {
            throw new ImportException(__('imports.errors.pdf_unreadable'));
        }
    }

    /**
     * Reads the beginning of the report, for detection during an upload.
     *
     * Only the first page is kept — a report's title, period and column heads
     * are always on it — but the library has no way to read one page of a
     * PDF: parseFile() builds the whole document and the page is taken from
     * what comes back. This is the expensive call in an upload, not a cheap
     * one, which is why parser() below bounds what it is allowed to build.
     */
    public static function head(string $path, int $rows = 30): Grid
    {
        return self::read($path, maxPages: 1, maxLines: $rows);
    }

    public static function full(string $path): Grid
    {
        return self::read($path, maxPages: null, maxLines: null);
    }

    private static function read(string $path, ?int $maxPages, ?int $maxLines): Grid
    {
        self::validateContainer($path);

        $lines = self::lines($path, $maxPages);

        if ($maxLines !== null) {
            $lines = array_slice($lines, 0, $maxLines);
        }

        if ($lines === []) {
            // A scan has no text layer at all. Saying so is more useful than
            // reporting the report as unrecognised.
            throw new ImportException(__('imports.errors.pdf_without_text'));
        }

        return new Grid(self::toColumns($lines));
    }

    /**
     * Every printed line, top to bottom, as cells ordered left to right.
     *
     * @return array<int, array<int, array{float, string}>>
     */
    private static function lines(string $path, ?int $maxPages): array
    {
        $document = null;
        $pages = [];

        try {
            $document = self::parser()->parseFile($path);
            $pages = $document->getPages();

            if ($maxPages !== null) {
                $pages = array_slice($pages, 0, $maxPages);
            }

            $lines = [];

            foreach ($pages as $page) {
                foreach (self::linesOfPage(self::chunks($page->getDataTm())) as $line) {
                    $lines[] = $line;
                }
            }

            return $lines;
        } catch (PdfLimitException $exception) {
            throw new ImportException(__('imports.errors.file_too_large'), 0, $exception);
        } catch (Throwable $exception) {
            throw new ImportException(__('imports.errors.pdf_unreadable'), 0, $exception);
        } finally {
            // Page::getTextArray() pushes object hashes onto the static stack
            // without clearing them, and Document <-> PDFObject cycles retain
            // parsed streams until collected; clean up for long-lived workers.
            PDFObject::$recursionStack = [];
            unset($pages, $document);
            gc_collect_cycles();
        }
    }

    /**
     * A parser told to keep only what a printed report is read for, with
     * cumulative decoded-byte, object-count, CMap, /Contents, page-tree, and
     * LZW-step budgets.
     *
     * The library's defaults are to retain every image's raw bytes, enforce
     * decode limits only per stream, allow 5,000 nesting levels, and walk the
     * page tree without rejecting DAG fan-out. A printed report never reads
     * images and stays well inside the budgets below.
     */
    private static function parser(): Parser
    {
        $maxDecodedBytes = max(1024, (int) config('accounting.upload.pdf_max_decoded_bytes', 32 * 1024 * 1024));
        $maxObjects = max(10, (int) config('accounting.upload.pdf_max_objects', 20_000));
        $maxPages = max(1, (int) config('accounting.upload.pdf_max_pages', 1_000));
        $maxLzwSteps = max(100, (int) config('accounting.upload.pdf_max_lzw_steps', 2_000_000));
        $maxCmapEntries = max(64, (int) config('accounting.upload.pdf_max_cmap_entries', 4_096));
        $maxPageContentsEntries = max(1, (int) config('accounting.upload.pdf_max_page_contents_entries', 256));
        $maxPageContentBytes = max(1024, (int) config('accounting.upload.pdf_max_page_content_bytes', 4 * 1024 * 1024));

        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit($maxDecodedBytes);
        $config->setMaxNestingDepth(64);

        return new BoundedPdfParser(
            cfg: [],
            config: $config,
            maxDecodedBytes: $maxDecodedBytes,
            maxObjects: $maxObjects,
            maxPages: $maxPages,
            maxLzwSteps: $maxLzwSteps,
            maxCmapEntries: $maxCmapEntries,
            maxPageContentsEntries: $maxPageContentsEntries,
            maxPageContentBytes: $maxPageContentBytes,
        );
    }

    /**
     * Placed strings on one page as [x, y, text], highest baseline first.
     *
     * @param  array<mixed>  $data  pairs of transformation matrix and string
     * @return array<int, array{float, float, string}>
     */
    private static function chunks(array $data): array
    {
        $chunks = [];

        foreach ($data as $entry) {
            if (! is_array($entry) || ! isset($entry[0], $entry[1]) || ! is_array($entry[0])) {
                continue;
            }

            [$matrix, $text] = [$entry[0], $entry[1]];

            if (! is_string($text) || ! isset($matrix[4], $matrix[5])) {
                continue;
            }

            $chunks[] = [(float) $matrix[4], (float) $matrix[5], $text];
        }

        // A report writer emits columns in its own order, not left to right.
        usort($chunks, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        return $chunks;
    }

    /**
     * @param  array<int, array{float, float, string}>  $chunks
     * @return array<int, array<int, array{float, string}>>
     */
    private static function linesOfPage(array $chunks): array
    {
        $lines = [];

        /** @var array<int, array{float, string}> $current */
        $current = [];
        $baseline = null;

        foreach ($chunks as [$x, $y, $text]) {
            if ($baseline !== null && abs($baseline - $y) <= self::LINE_TOLERANCE) {
                $current[] = [$x, $text];

                continue;
            }

            $finished = self::cellsOfLine($current);

            if ($finished !== []) {
                $lines[] = $finished;
            }

            $baseline = $y;
            $current = [[$x, $text]];
        }

        $finished = self::cellsOfLine($current);

        if ($finished !== []) {
            $lines[] = $finished;
        }

        return $lines;
    }

    /**
     * @param  array<int, array{float, string}>  $chunks
     * @return array<int, array{float, string}>
     */
    private static function cellsOfLine(array $chunks): array
    {
        usort($chunks, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $cells = [];
        $left = null;
        $text = '';

        foreach ($chunks as [$x, $chunk]) {
            // Words of one wrapped cell arrive separately at the same place.
            if ($left !== null && abs($left - $x) < self::CELL_TOLERANCE) {
                $text .= $chunk;

                continue;
            }

            if ($left !== null) {
                $cells[] = [$left, $text];
            }

            $left = $x;
            $text = $chunk;
        }

        if ($left !== null) {
            $cells[] = [$left, $text];
        }

        $trimmed = [];

        foreach ($cells as [$x, $value]) {
            $value = Value::text($value);

            if ($value !== null) {
                $trimmed[] = [$x, $value];
            }
        }

        return $trimmed;
    }

    /**
     * Assigns every cell to a column, giving the Grid straight edges.
     *
     * @param  array<int, array<int, array{float, string}>>  $lines
     * @return array<int, array<int, string|null>>
     */
    private static function toColumns(array $lines): array
    {
        $columns = self::columnRanges($lines);
        $rows = [];

        foreach ($lines as $line) {
            /** @var array<int, string> $row */
            $row = [];

            foreach ($line as [$x, $text]) {
                $column = self::nearestColumn($x, $columns);

                // Two cells competing for one column keep their reading
                // order rather than overwriting each other.
                while (isset($row[$column])) {
                    $column++;
                }

                $row[$column] = $text;
            }

            ksort($row);
            $width = $row === [] ? 0 : (int) max(array_keys($row)) + 1;
            $rows[] = array_map(
                static fn (int $index): ?string => $row[$index] ?? null,
                range(0, max(0, $width - 1)),
            );
        }

        return $rows;
    }

    /**
     * The x range each column occupies, measured from the table's own shape.
     *
     * @param  array<int, array<int, array{float, string}>>  $lines
     * @return array<int, array{min: float, max: float}>
     */
    private static function columnRanges(array $lines): array
    {
        $width = self::tableWidth($lines);

        /** @var array<int, array{min: float, max: float}> $ranges */
        $ranges = [];

        foreach ($lines as $line) {
            if (count($line) !== $width) {
                continue;
            }

            foreach ($line as $index => [$x]) {
                $ranges[$index] = [
                    'min' => min($ranges[$index]['min'] ?? $x, $x),
                    'max' => max($ranges[$index]['max'] ?? $x, $x),
                ];
            }
        }

        return $ranges;
    }

    /**
     * How many columns the table has.
     *
     * The shape that accounts for the most text on the page is the table's,
     * because a line of the table carries one string per column while
     * everything else on the page — the title, a wrapped account name, a page
     * number — carries one or two. Counting lines instead of text is not
     * enough: a report with many long names has more wrapped lines than data
     * rows, and would be read as a single-column document.
     *
     * @param  array<int, array<int, array{float, string}>>  $lines
     */
    private static function tableWidth(array $lines): int
    {
        /** @var array<int, int> $cells */
        $cells = [];

        foreach ($lines as $line) {
            $width = count($line);
            $cells[$width] = ($cells[$width] ?? 0) + $width;
        }

        $best = 0;
        $most = 0;

        foreach ($cells as $width => $total) {
            // A tie goes to the wider shape: more columns is never worse than
            // fewer, since a cell nothing claims lands in the first free one.
            if ($total > $most || ($total === $most && $width > $best)) {
                $best = $width;
                $most = $total;
            }
        }

        return $best;
    }

    /**
     * @param  array<int, array{min: float, max: float}>  $columns
     */
    private static function nearestColumn(float $x, array $columns): int
    {
        $best = 0;
        $shortest = INF;

        foreach ($columns as $index => $range) {
            $distance = match (true) {
                $x < $range['min'] => $range['min'] - $x,
                $x > $range['max'] => $x - $range['max'],
                default => 0.0,
            };

            if ($distance < $shortest) {
                $shortest = $distance;
                $best = $index;
            }
        }

        return $best;
    }
}
