<?php

namespace App\Imports\Parsers\PlusMinus;

use App\Enums\ReportType;
use App\Enums\SourceSystem;
use App\Imports\Contracts\ReportParser;
use App\Imports\Support\Grid;
use App\Imports\Support\HeaderMap;
use App\Imports\Support\ParseResult;
use App\Imports\Support\ReportMeta;
use App\Imports\Support\Totals;
use App\Imports\Support\Value;
use Generator;

/**
 * Синтетична оборотна ведомост — the synthetic trial balance.
 *
 * Layout: a header block (title, period, currency, company, EIK), a two-line
 * column header, one row per account and a closing "Общо за периода" row
 * whose figures are kept as the report's own totals for validation.
 */
class TrialBalanceParser implements ReportParser
{
    private const COLUMNS = [
        'code' => ['Код', 'Сметка', 'Код на сметка'],
        'name' => ['Име', 'Наименование', 'Име на сметка'],
    ];

    public function source(): SourceSystem
    {
        return SourceSystem::PlusMinus;
    }

    public function type(): ReportType
    {
        return ReportType::TrialBalance;
    }

    public function supports(Grid $head): bool
    {
        $title = mb_strtolower((string) ($head->text(0, 0) ?? ''));

        if (! str_contains($title, 'оборотна ведомост')) {
            return false;
        }

        // "За сметка" is the analytical variant handled by another parser.
        if (str_contains($title, 'за сметка') || str_contains($title, 'аналитична')) {
            return false;
        }

        return str_contains($title, 'синтетична') || $head->findRow('Код', 0, 12) !== null;
    }

    public function meta(Grid $head): ReportMeta
    {
        return ReportMeta::fromHeader($head, $this->source(), $this->type());
    }

    public function parse(Grid $grid): ParseResult
    {
        $headerRow = $this->headerRow($grid);
        $map = $this->columnMap($grid, $headerRow);
        $totals = new Totals;

        // Trial balances are at most a few hundred rows, so materialise them
        // and hand the caller a complete totals object straight away.
        $rows = iterator_to_array($this->rows($grid, $headerRow, $map, $totals));

        return new ParseResult(
            meta: $this->meta($grid),
            rows: $rows,
            totals: $totals,
            headerMap: $map->toArray(),
        );
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(Grid $grid, int $headerRow, HeaderMap $map, Totals $totals): Generator
    {
        $codeColumn = $map->index('code', 0);
        $nameColumn = $map->index('name', 1);
        $amounts = $this->amountColumns($nameColumn);
        $rowNo = 0;

        for ($row = $headerRow + 1; $row < $grid->rowCount(); $row++) {
            if ($grid->isRowEmpty($row)) {
                continue;
            }

            $code = Value::text($grid->cell($row, $codeColumn));
            $name = Value::text($grid->cell($row, $nameColumn));

            // Closing row: "Общо за периода:" sits in the name column.
            if ($code === null && $name !== null && mb_stripos($name, 'общо') !== false) {
                $totals->set('report', $this->amounts($grid, $row, $amounts));

                continue;
            }

            if (! Value::isAccountCode($code)) {
                continue;
            }

            yield array_merge(
                ['account_code' => $code, 'account_name' => $name, 'row_no' => $rowNo++],
                $this->amounts($grid, $row, $amounts),
            );
        }
    }

    /**
     * Amount columns sit immediately after the account name, in the fixed
     * order opening debit/credit, turnover debit/credit, closing debit/credit.
     *
     * @return array<string, int>
     */
    private function amountColumns(int $nameColumn): array
    {
        return [
            'opening_debit' => $nameColumn + 1,
            'opening_credit' => $nameColumn + 2,
            'turnover_debit' => $nameColumn + 3,
            'turnover_credit' => $nameColumn + 4,
            'closing_debit' => $nameColumn + 5,
            'closing_credit' => $nameColumn + 6,
        ];
    }

    /**
     * @param  array<string, int>  $columns
     * @return array<string, float>
     */
    private function amounts(Grid $grid, int $row, array $columns): array
    {
        $amounts = [];

        foreach ($columns as $name => $column) {
            $amounts[$name] = Value::money($grid->cell($row, $column));
        }

        return $amounts;
    }

    private function headerRow(Grid $grid): int
    {
        // The second header line carries "Код" and "Име".
        for ($row = 0; $row < min(20, $grid->rowCount()); $row++) {
            $first = mb_strtolower((string) ($grid->text($row, 0) ?? ''));
            $second = mb_strtolower((string) ($grid->text($row, 1) ?? ''));

            if ($first === 'код' && in_array($second, ['име', 'наименование'], true)) {
                return $row;
            }
        }

        return $grid->findRow('Салдо в началото', 0, 20) ?? 6;
    }

    private function columnMap(Grid $grid, int $headerRow): HeaderMap
    {
        return HeaderMap::resolve($grid, [$headerRow], self::COLUMNS);
    }
}
