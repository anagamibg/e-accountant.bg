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
 * Синтетична хронологична ведомост — the chronological ledger.
 *
 * The sheet is a sequence of per-account blocks:
 *
 *   401 - Доставчици          <- block heading, "code - name"
 *   Начално салдо             <- opening balance, no date
 *   05.01.2026 ...            <- one row per posting
 *   Обороти през периода      <- block turnover subtotal
 *   Крайно салдо              <- closing balance
 *
 * Only dated rows become ledger entries. Subtotal rows are kept as the
 * report's own per-account turnovers so the import can be reconciled against
 * the trial balance. Every posting appears in two blocks — once under its own
 * account and once under the contra account — so aggregates must always group
 * by the block's account code.
 */
class LedgerParser implements ReportParser
{
    private const COLUMNS = [
        'date' => ['Дата'],
        'doc_type' => ['Док', 'Документ'],
        'doc_number' => ['Док. N', 'Док N', 'Документ N', 'Номер'],
        'qty_debit' => ['Кол Дебит', 'Количество Дебит'],
        'qty_credit' => ['Кол Кредит', 'Количество Кредит'],
        'qty_balance' => ['Салдо Кол', 'Количество Салдо'],
        'contra_account_code' => ['Коресп. сметка', 'Кореспондираща сметка'],
        'contra_analytic' => ['Коресп. аналит. признак', 'Кореспондиращ аналитичен признак'],
        'leading_analytic' => ['Водещ аналит. признак', 'Водещ аналитичен признак'],
        'comment' => ['Коментар', 'Основание'],
        'debit' => ['Обороти Дебит', 'Дебит'],
        'credit' => ['Обороти Кредит', 'Кредит'],
        'running_balance' => ['Салдо'],
    ];

    public function source(): SourceSystem
    {
        return SourceSystem::PlusMinus;
    }

    public function type(): ReportType
    {
        return ReportType::Ledger;
    }

    public function supports(Grid $head): bool
    {
        $title = mb_strtolower((string) ($head->text(0, 0) ?? ''));

        return str_contains($title, 'хронологична');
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

        // Rows are streamed: the totals object is only complete once the
        // caller has finished iterating.
        return new ParseResult(
            meta: $this->meta($grid),
            rows: $this->rows($grid, $headerRow, $map, $totals),
            totals: $totals,
            headerMap: $map->toArray(),
        );
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(Grid $grid, int $headerRow, HeaderMap $map, Totals $totals): Generator
    {
        $dateColumn = $map->index('date', 0);
        $accountNames = [];
        $currentAccount = null;
        $rowNo = 0;

        for ($row = $headerRow + 1; $row < $grid->rowCount(); $row++) {
            if ($grid->isRowEmpty($row)) {
                continue;
            }

            $first = Value::text($grid->cell($row, $dateColumn));

            if ($first === null) {
                continue;
            }

            if (mb_stripos($first, 'съставител') !== false) {
                break;
            }

            // Block heading: "401 - Доставчици".
            if (preg_match('/^(\d{3,10})\s*[-–—]\s*(.+)$/u', $first, $matches) === 1) {
                $currentAccount = $matches[1];
                $accountNames[$currentAccount] = Value::text($matches[2]);
                $totals->set('account_names', $accountNames);

                continue;
            }

            // Subtotal rows carry no date.
            if (mb_stripos($first, 'обороти през периода') !== false) {
                if ($currentAccount !== null) {
                    $totals->put('accounts', $currentAccount, [
                        'debit' => Value::money($map->value($grid, $row, 'debit')),
                        'credit' => Value::money($map->value($grid, $row, 'credit')),
                    ]);
                }

                continue;
            }

            if (mb_stripos($first, 'салдо') !== false) {
                continue;
            }

            $date = Value::date($grid->cell($row, $dateColumn));

            if ($date === null || $currentAccount === null) {
                continue;
            }

            yield [
                'account_code' => $currentAccount,
                'entry_date' => $date->toDateString(),
                'doc_type' => Value::text($map->value($grid, $row, 'doc_type')),
                'doc_number' => Value::documentNumber($map->value($grid, $row, 'doc_number')),
                'qty_debit' => Value::quantity($map->value($grid, $row, 'qty_debit')),
                'qty_credit' => Value::quantity($map->value($grid, $row, 'qty_credit')),
                'qty_balance' => Value::quantity($map->value($grid, $row, 'qty_balance')),
                'contra_account_code' => $this->accountCode($map->value($grid, $row, 'contra_account_code')),
                'contra_analytic' => Value::text($map->value($grid, $row, 'contra_analytic')),
                'leading_analytic' => Value::text($map->value($grid, $row, 'leading_analytic')),
                'comment' => Value::text($map->value($grid, $row, 'comment')),
                'debit' => Value::money($map->value($grid, $row, 'debit')),
                'credit' => Value::money($map->value($grid, $row, 'credit')),
                'running_balance' => Value::money($map->value($grid, $row, 'running_balance')),
                'row_no' => $rowNo++,
            ];
        }
    }

    /** Contra account codes arrive as floats such as 503.0. */
    private function accountCode(mixed $value): ?string
    {
        $text = Value::documentNumber($value);

        if ($text === null) {
            return null;
        }

        return preg_match('/^\d{3,10}$/', $text) === 1 ? $text : Value::text($value);
    }

    private function headerRow(Grid $grid): int
    {
        for ($row = 0; $row < min(20, $grid->rowCount()); $row++) {
            if (mb_strtolower((string) ($grid->text($row, 0) ?? '')) === 'дата') {
                return $row;
            }
        }

        return 5;
    }
}
