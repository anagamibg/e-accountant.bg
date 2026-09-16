<?php

namespace App\Imports;

use App\Imports\Contracts\ReportParser;
use App\Imports\Exceptions\ImportException;
use App\Imports\Support\Grid;

/**
 * Finds the parser that recognises an uploaded file.
 *
 * Detection only looks at the first rows of the sheet, so identifying a file
 * is cheap enough to run inline while the accountant waits.
 */
class ParserRegistry
{
    /** @var array<int, ReportParser> */
    private array $parsers;

    /**
     * @param  array<int, ReportParser>  $parsers
     */
    public function __construct(array $parsers = [])
    {
        $this->parsers = $parsers === [] ? $this->defaults() : $parsers;
    }

    public function detect(Grid $head): ?ReportParser
    {
        foreach ($this->parsers as $parser) {
            if ($parser->supports($head)) {
                return $parser;
            }
        }

        return null;
    }

    public function detectOrFail(Grid $head): ReportParser
    {
        $parser = $this->detect($head);

        if ($parser === null) {
            throw new ImportException(__('imports.errors.unrecognised'));
        }

        return $parser;
    }

    /**
     * @return array<int, ReportParser>
     */
    public function all(): array
    {
        return $this->parsers;
    }

    /**
     * Registered parsers, most specific first.
     *
     * The analytical trial balance must be tested before the synthetic one:
     * both titles start with "Оборотна ведомост". The printed report is tested
     * first for the same reason — it is the most specific title of the three.
     *
     * @return array<int, ReportParser>
     */
    private function defaults(): array
    {
        return [
            new Parsers\Printed\TrialBalanceParser,
            new Parsers\PlusMinus\LedgerParser,
            new Parsers\PlusMinus\AnalyticalBalanceParser,
            new Parsers\PlusMinus\TrialBalanceParser,
        ];
    }
}
