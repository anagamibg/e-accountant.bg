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
 * Оборотна ведомост "За сметка" — trial balance by analytic dimension.
 *
 * The sheet is a sequence of blocks: a bare account code on its own row, then
 * one row per analytic value ("ДОСТАВЧИЦИ:АААкаунтинг Плюс ЕООД"), then a
 * subtotal row "Обороти за периода за сметка 401:". Analytic values are colon
 * separated and can be nested more than two levels deep. Rows labelled
 * "Без АП" carry the postings booked without an analytic value.
 */
class AnalyticalBalanceParser implements ReportParser
{
    private const COLUMNS = [
        'analytic' => ['Аналитичен признак', 'Аналитичен', 'Признак'],
    ];

    public function source(): SourceSystem
    {
        return SourceSystem::PlusMinus;
    }

    public function type(): ReportType
    {
        return ReportType::AnalyticalBalance;
    }

    public function supports(Grid $head): bool
    {
        $title = mb_strtolower((string) ($head->text(0, 0) ?? ''));

        if (! str_contains($title, 'оборотна ведомост')) {
            return false;
        }

        return str_contains($title, 'за сметка')
            || str_contains($title, 'аналитична')
            || $head->findRow('Аналитичен признак', 0, 15) !== null;
    }

    public function meta(Grid $head): ReportMeta
    {
        return ReportMeta::fromHeader($head, $this->source(), $this->type());
    }

    public function parse(Grid $grid): ParseResult
    {
        $headerRow = $this->headerRow($grid);
        $map = HeaderMap::resolve($grid, [$headerRow], self::COLUMNS);
        $totals = new Totals;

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
        $labelColumn = $map->index('analytic', 0);
        $amounts = $this->amountColumns($labelColumn);
        $currentAccount = null;
        $rowNo = 0;

        for ($row = $headerRow + 1; $row < $grid->rowCount(); $row++) {
            if ($grid->isRowEmpty($row)) {
                continue;
            }

            $label = Value::text($grid->cell($row, $labelColumn));

            if ($label === null) {
                continue;
            }

            // Signature block at the bottom of the sheet.
            if (mb_stripos($label, 'съставител') !== false) {
                break;
            }

            // A bare account code opens a new block.
            if (Value::isAccountCode($label)) {
                $currentAccount = $label;

                continue;
            }

            // Subtotal row of the current block.
            if (preg_match('/за сметка\s*(\d+)/ui', $label, $matches) === 1) {
                $totals->put('accounts', $matches[1], $this->amounts($grid, $row, $amounts));

                continue;
            }

            if ($currentAccount === null) {
                continue;
            }

            $levels = $this->levels($label);

            yield array_merge([
                'account_code' => $currentAccount,
                'analytic_path' => $label,
                'analytic_levels' => $levels,
                'analytic_group' => $levels[0] ?? null,
                'analytic_name' => $levels === [] ? $label : $levels[count($levels) - 1],
                'row_no' => $rowNo++,
            ], $this->amounts($grid, $row, $amounts));
        }
    }

    /**
     * @return array<int, string>
     */
    private function levels(string $path): array
    {
        $levels = array_values(array_filter(array_map(
            static fn (string $part): string => trim($part),
            explode(':', $path),
        ), static fn (string $part): bool => $part !== ''));

        return $levels;
    }

    /**
     * @return array<string, int>
     */
    private function amountColumns(int $labelColumn): array
    {
        return [
            'opening_debit' => $labelColumn + 1,
            'opening_credit' => $labelColumn + 2,
            'turnover_debit' => $labelColumn + 3,
            'turnover_credit' => $labelColumn + 4,
            'closing_debit' => $labelColumn + 5,
            'closing_credit' => $labelColumn + 6,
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
        return $grid->findRow('Аналитичен признак', 0, 20)
            ?? $grid->findRow('Салдо в началото', 0, 20)
            ?? 7;
    }
}
