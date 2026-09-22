<?php

namespace App\Imports\Exceptions;

/**
 * Thrown when a PDF exceeds a cumulative decompression, object-count,
 * page-tree, or filter-step budget.
 *
 * Distinct from generic filter/parse errors so Smalot\PdfParser's
 * ignore_filter_decoding_errors setting and Document::buildDetails()'s catch
 * block can never swallow a resource-limit breach.
 */
class PdfLimitException extends ImportException {}
