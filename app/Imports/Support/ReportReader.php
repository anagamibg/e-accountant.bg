<?php

namespace App\Imports\Support;

/**
 * Loads an uploaded report into a Grid, whatever shape it arrived in.
 *
 * The import pipeline reads files only through this class, so support for
 * another container — a print-out instead of a spreadsheet — is a question of
 * how the file is opened and never of how a report is understood.
 *
 * The container is decided by the file's own signature rather than by its
 * extension: accounting packages are known to save an HTML table as .xls, and
 * an accountant renaming a file should not change what the portal reads.
 */
final class ReportReader
{
    /**
     * Cheap pre-flight container check run before inline sniffing or queuing.
     */
    public static function validateContainer(string $path): void
    {
        if (PdfReader::looksLikePdf($path)) {
            PdfReader::validateContainer($path);

            return;
        }

        SpreadsheetReader::validateContainer($path);
    }

    /**
     * Reports whether the container fits inside the synchronous web-worker
     * budget; oversized ZIP workbooks defer to ParseImportJob on the CLI worker.
     */
    public static function fitsSyncBudget(string $path): bool
    {
        if (PdfReader::looksLikePdf($path)) {
            return true;
        }

        return SpreadsheetReader::fitsSyncBudget($path);
    }

    /**
     * Reads the first rows only, which is what identifies a file.
     *
     * Cheap for a spreadsheet, where a read filter stops at the row asked
     * for. Not cheap for a print-out: a PDF cannot be read a page at a time,
     * so the whole document is built and the first rows taken off it. See
     * PdfReader::parser() for what keeps that bounded.
     */
    public static function head(string $path, int $rows = 30): Grid
    {
        return PdfReader::looksLikePdf($path)
            ? PdfReader::head($path, $rows)
            : SpreadsheetReader::head($path, $rows);
    }

    public static function full(string $path): Grid
    {
        return PdfReader::looksLikePdf($path)
            ? PdfReader::full($path)
            : SpreadsheetReader::full($path);
    }
}
