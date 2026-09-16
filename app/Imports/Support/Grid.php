<?php

namespace App\Imports\Support;

/**
 * A rectangular block of raw cell values addressed by zero-based indexes.
 *
 * Parsers never read a sheet directly: they receive a Grid, which keeps the
 * header sniffing code and the row parsing code working on the same shape
 * whether the source is .xls, .xlsx, an HTML table or a CSV file.
 */
final class Grid
{
    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    public function __construct(private readonly array $rows) {}

    /**
     * @return array<int, array<int, mixed>>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }

    public function cell(int $row, int $column): mixed
    {
        return $this->rows[$row][$column] ?? null;
    }

    public function text(int $row, int $column): ?string
    {
        return Value::text($this->cell($row, $column));
    }

    /** The whole row joined into one string, for header detection. */
    public function rowText(int $row): string
    {
        $cells = $this->rows[$row] ?? [];

        return trim(implode(' ', array_map(
            static fn ($cell): string => (string) (Value::text($cell) ?? ''),
            $cells,
        )));
    }

    public function isRowEmpty(int $row): bool
    {
        // Asked once per row of an import, so it stops at the first cell with
        // anything in it rather than normalising every cell of the row into
        // one string first — which meant a unicode regex per cell purely to
        // decide whether the row was worth reading.
        foreach ($this->rows[$row] ?? [] as $cell) {
            if ($cell === null || $cell === '') {
                continue;
            }

            if (Value::text($cell) !== null) {
                return false;
            }
        }

        return true;
    }

    /** First row index whose text contains the needle, or null. */
    public function findRow(string $needle, int $from = 0, ?int $to = null): ?int
    {
        $to ??= $this->rowCount() - 1;

        for ($row = $from; $row <= $to && $row < $this->rowCount(); $row++) {
            if (mb_stripos($this->rowText($row), $needle) !== false) {
                return $row;
            }
        }

        return null;
    }

    /** All text in the first rows, used by parsers to recognise a report. */
    public function headText(int $rows = 10): string
    {
        $parts = [];

        for ($row = 0; $row < min($rows, $this->rowCount()); $row++) {
            $parts[] = $this->rowText($row);
        }

        return trim(implode("\n", $parts));
    }

    /** Column count of the widest row. */
    public function width(): int
    {
        $width = 0;

        foreach ($this->rows as $row) {
            $width = max($width, count($row));
        }

        return $width;
    }
}
