<?php

namespace App\Imports\Support;

/**
 * Everything a parser produces for one file.
 *
 * Rows are handed over as an iterable so a large ledger can be streamed into
 * the database in batches instead of being held in memory as one array. The
 * totals object is filled while the rows are consumed, so read it only after
 * iterating.
 */
final class ParseResult
{
    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $headerMap
     */
    public function __construct(
        public readonly ReportMeta $meta,
        public readonly iterable $rows,
        public readonly Totals $totals = new Totals,
        public readonly array $headerMap = [],
    ) {}
}
