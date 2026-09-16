<?php

namespace App\Imports\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A user-facing, already-localised import error safe to surface in flash
 * messages, preview screens, and failure notifications.
 *
 * Raw exceptions from PhpSpreadsheet, PdfParser, or MariaDB frequently embed
 * server filesystem paths or SQL statements and must never be shown verbatim.
 */
class ImportException extends RuntimeException
{
    public static function safeMessage(Throwable $exception, string $fallbackKey = 'imports.errors.parse_failed'): string
    {
        if ($exception instanceof self) {
            return $exception->getMessage();
        }

        return __($fallbackKey);
    }
}
