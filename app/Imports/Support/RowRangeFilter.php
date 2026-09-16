<?php

namespace App\Imports\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Restricts a spreadsheet read to bounded row and column coordinates, so
 * neither header sniffing nor full parsing pays for sparse cells placed at
 * extreme coordinates such as XFD1048576.
 */
final class RowRangeFilter implements IReadFilter
{
    public function __construct(
        private readonly int $startRow,
        private readonly int $endRow,
        private readonly ?int $maxColumns = null,
    ) {}

    public function readCell($columnAddress, $row, $worksheetName = ''): bool
    {
        if ($row < $this->startRow || $row > $this->endRow) {
            return false;
        }

        if ($this->maxColumns !== null && Coordinate::columnIndexFromString($columnAddress) > $this->maxColumns) {
            return false;
        }

        return true;
    }
}
