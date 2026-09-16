<?php

namespace App\Imports\Support;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Normalises raw spreadsheet cell values.
 *
 * Exports from Bulgarian accounting software are inconsistent: amounts arrive
 * as floats with rounding noise or as strings with a comma decimal separator
 * and non-breaking spaces, document numbers arrive as floats, and dates are
 * sometimes real Excel dates and sometimes "dd.mm.yyyy" text.
 */
final class Value
{
    /** Amount as a float rounded to cents, with floating point noise removed. */
    public static function money(mixed $value): float
    {
        $number = self::number($value);

        return abs($number) < 0.005 ? 0.0 : round($number, 2);
    }

    /** Quantity as a float rounded to three decimals. */
    public static function quantity(mixed $value): float
    {
        $number = self::number($value);

        return abs($number) < 0.0005 ? 0.0 : round($number, 3);
    }

    public static function number(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $text = self::text($value) ?? '';

        // Strip thousand separators and currency symbols, keep sign and decimals.
        $text = str_replace(["\u{00A0}", "\u{202F}", ' ', "'", '€', 'лв.', 'лв', 'BGN', 'EUR'], '', $text);
        $text = str_replace(',', '.', $text);

        // A number may still carry stray characters; keep the numeric core.
        if (preg_match('/-?\d+(?:\.\d+)?/', $text, $matches) !== 1) {
            return 0.0;
        }

        return (float) $matches[0];
    }

    /** Trimmed text with collapsed whitespace, or null when empty. */
    public static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_float($value) || is_int($value)) {
            $value = self::numberToString($value);
        }

        if (! is_string($value)) {
            $value = (string) $value;
        }

        $value = str_replace(["\u{00A0}", "\u{202F}", "\u{FEFF}"], ' ', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Document number as text.
     *
     * Numbers such as 1000013159 arrive as floats and must not be rendered
     * as "1000013159.0" or in scientific notation.
     */
    public static function documentNumber(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_float($value) || is_int($value)) {
            return self::numberToString($value);
        }

        return self::text($value);
    }

    /**
     * Parses a date cell, accepting Excel serial numbers and dd.mm.yyyy text.
     */
    public static function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            try {
                return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
            } catch (Throwable) {
                return null;
            }
        }

        $text = self::text($value);

        if ($text === null) {
            return null;
        }

        foreach (['d.m.Y', 'd.m.y', 'd/m/Y', 'Y-m-d', 'd-m-Y'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat($format.'|', $text);
            } catch (Throwable) {
                continue;
            }

            // Reject values the format merely tolerated, so "12" never
            // becomes a date.
            if ($parsed !== null && $parsed->format($format) === $text) {
                return $parsed->startOfDay();
            }
        }

        return null;
    }

    /**
     * True when the cell looks like an account code.
     *
     * Some packages print the analytic level as part of the code — 401/1,
     * 601/2/2 — so a suffix is part of the code and not a stray character.
     */
    public static function isAccountCode(mixed $value): bool
    {
        $text = self::text($value);

        return $text !== null && preg_match('#^\d{3,10}(?:/\d{1,4})*$#', $text) === 1;
    }

    private static function numberToString(float|int $value): string
    {
        if (is_int($value) || (float) (int) $value === (float) $value) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }
}
