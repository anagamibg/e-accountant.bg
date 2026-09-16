<?php

namespace App\Imports\Contracts;

use App\Enums\ReportType;
use App\Enums\SourceSystem;
use App\Imports\Support\Grid;
use App\Imports\Support\ParseResult;
use App\Imports\Support\ReportMeta;

/**
 * Reads one kind of accounting report into portal rows.
 *
 * Adding support for another accounting package means adding classes that
 * implement this interface and registering them; nothing else in the import
 * pipeline needs to change.
 */
interface ReportParser
{
    public function source(): SourceSystem;

    public function type(): ReportType;

    /**
     * Whether this parser recognises the file from its first rows only.
     *
     * Detection must never need the whole file: uploads are sniffed with a
     * read filter that loads a couple of dozen rows.
     */
    public function supports(Grid $head): bool;

    /** Header information, read from the same first rows used for detection. */
    public function meta(Grid $head): ReportMeta;

    /** Parses the complete sheet. */
    public function parse(Grid $grid): ParseResult;
}
