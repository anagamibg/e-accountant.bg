<?php

namespace Tests\Support;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

/**
 * Builds synthetic Плюс Минус exports for the parser tests.
 *
 * The fixtures mirror the real files' structure — header block, two-line
 * column header, per-account blocks, subtotal rows — with invented company
 * and partner names, so no customer data ever reaches the repository.
 *
 * All three reports describe the same four transactions, so the trial
 * balance, the analytic breakdown and the ledger reconcile with each other
 * exactly as a real month's exports would:
 *
 *   31.01  invoice a customer 5 000      Dr 411 / Cr 703
 *   15.02  customer pays 4 500           Dr 503 / Cr 411
 *   10.03  supplier invoices 1 000       Dr 602 / Cr 401
 *   12.04  pay the supplier 800          Dr 401 / Cr 503
 */
class ReportFixture
{
    public const COMPANY = 'ТЕСТ КОМПАНИЯ ЕООД';

    public const EIK = '999888777';

    /** Writes a synthetic synthetic trial balance and returns its path. */
    public static function trialBalance(
        string $from = '01.01.2026',
        string $to = '30.06.2026',
        string $currency = 'Евро (€)',
    ): string {
        $rows = [
            ['Оборотна ведомост - Синтетична'],
            ["Период: {$from} - {$to}"],
            ["Валута: {$currency}"],
            ['Фирма: '.self::COMPANY],
            ['ЕИК:'.self::EIK],
            ['Сметка', null, 'Салдо в началото на периода', null, 'Обороти през периода', null, 'Салдо в края на периода'],
            ['Код', 'Име', 'Дебит', 'Кредит', 'Дебит', 'Кредит', 'Дебит', 'Кредит'],
            ['101', 'Основен капитал, изискващ регистрация', null, 1300.0, null, null, null, 1300.0],
            ['401', 'Доставчици', null, null, 800.0, 1000.0, null, 200.0],
            ['411', 'Клиенти', 500.0, null, 5000.0, 4500.0, 1000.0, null],
            ['503', 'Разплащателна сметка в левове', 800.0, null, 4500.0, 800.0, 4500.0, null],
            ['602', 'Разходи за външни услуги', null, null, 1000.0, null, 1000.0, null],
            ['703', 'Приходи от продажби на услуги', null, null, null, 5000.0, null, 5000.0],
            [null, 'Общо за периода:', 1300.0, 1300.0, 11300.0, 11300.0, 6500.0, 6500.0],
            [],
            ['Съставител/счетоводител/', null, null, null, 'Управител/представящ фирмата/'],
        ];

        return self::write($rows, 'trial-balance');
    }

    /**
     * Writes a synthetic analytic trial balance.
     *
     * Like the real exports it covers a hand-picked set of accounts, so its
     * debit and credit columns are not expected to agree.
     */
    public static function analyticalBalance(
        string $from = '01.01.2026',
        string $to = '30.06.2026',
    ): string {
        $rows = [
            ['Оборотна ведомост - За сметка'],
            ["Период: {$from} - {$to}"],
            ['Сметка: 401,411'],
            ['Валута: Евро (€)'],
            ['Фирма: '.self::COMPANY],
            ['ЕИК:'.self::EIK],
            [null, 'Салдо в началото на периода', null, 'Обороти през периода', null, 'Салдо в края на периода'],
            ['Аналитичен признак', 'Дебит', 'Кредит', 'Дебит', 'Кредит', 'Дебит', 'Кредит'],
            ['401'],
            ['ДОСТАВЧИЦИ:Първи Доставчик ЕООД', null, null, 800.0, 1000.0, null, 200.0],
            ['Обороти за периода за сметка 401:', null, null, 800.0, 1000.0, null, 200.0],
            ['411'],
            ['КЛИЕНТИ:Голям Клиент АД', 500.0, null, 5000.0, 4500.0, 1000.0, null],
            ['Без АП'],
            ['Обороти за периода за сметка 411:', 500.0, null, 5000.0, 4500.0, 1000.0, null],
            [],
            ['Съставител/счетоводител/', null, null, null, 'Управител/представящ фирмата/'],
        ];

        return self::write($rows, 'analytical-balance');
    }

    /**
     * Writes a synthetic chronological ledger.
     *
     * Every posting appears twice, once per account block, exactly as the
     * real export does.
     */
    public static function ledger(
        string $from = '01.01.2026',
        string $to = '30.06.2026',
    ): string {
        $rows = [
            ['Синтетична хронологична ведомост'],
            ["Период: {$from} - {$to}"],
            ['Валута: Евро (€)'],
            ['Фирма: '.self::COMPANY],
            ['ЕИК:'.self::EIK],
            [
                'Дата', 'Док', 'Док. N', 'Кол Дебит', 'Кол Кредит', 'Салдо Кол',
                'Коресп. сметка', 'Коресп. аналит. признак', 'Водещ аналит. признак',
                'Коментар', 'Обороти Дебит', 'Обороти Кредит', 'Салдо',
            ],

            ['401 - Доставчици'],
            ['Начално салдо', null, null, null, null, null, null, null, null, null, null, null, 0.0],
            ['10.03.2026', '+ФЕ', 1000001234.0, null, 1.0, -1.0, 602.0, 'РАЗХОДИ:602 Услуги', 'ДОСТАВЧИЦИ:Първи Доставчик ЕООД', null, null, 1000.0, -1000.0],
            ['12.04.2026', '-ББ', 41.0, null, null, -1.0, 503.0, 'БАНКОВИ СМЕТКИ:BG00TEST00000000000000', 'ДОСТАВЧИЦИ:Първи Доставчик ЕООД', '+ФЕ 1000001234', 800.0, null, -200.0],
            ['Обороти през периода', null, null, null, 1.0, null, null, null, null, null, 800.0, 1000.0],
            ['Крайно салдо', null, null, null, null, null, null, null, null, null, null, null, -200.0],

            ['411 - Клиенти'],
            ['Начално салдо', null, null, null, null, null, null, null, null, null, null, null, 500.0],
            ['31.01.2026', '-ФЕ', 7001.0, 1.0, null, 1.0, 703.0, 'ПРИХОДИ:703 Услуги', 'КЛИЕНТИ:Голям Клиент АД', null, 5000.0, null, 5500.0],
            ['15.02.2026', 'ББ', 20.0, null, null, 1.0, 503.0, 'БАНКОВИ СМЕТКИ:BG00TEST00000000000000', 'КЛИЕНТИ:Голям Клиент АД', '-ФЕ 7001', null, 4500.0, 1000.0],
            ['Обороти през периода', null, null, 1.0, null, null, null, null, null, null, 5000.0, 4500.0],
            ['Крайно салдо', null, null, null, null, null, null, null, null, null, null, null, 1000.0],

            ['503 - Разплащателна сметка в левове'],
            ['Начално салдо', null, null, null, null, null, null, null, null, null, null, null, 800.0],
            ['15.02.2026', 'ББ', 20.0, null, null, null, 411.0, 'КЛИЕНТИ:Голям Клиент АД', 'БАНКОВИ СМЕТКИ:BG00TEST00000000000000', null, 4500.0, null, 5300.0],
            ['12.04.2026', '-ББ', 41.0, null, null, null, 401.0, 'ДОСТАВЧИЦИ:Първи Доставчик ЕООД', 'БАНКОВИ СМЕТКИ:BG00TEST00000000000000', '+ФЕ 1000001234', null, 800.0, 4500.0],
            ['Обороти през периода', null, null, null, null, null, null, null, null, null, 4500.0, 800.0],
            ['Крайно салдо', null, null, null, null, null, null, null, null, null, null, null, 4500.0],

            ['602 - Разходи за външни услуги'],
            ['Начално салдо', null, null, null, null, null, null, null, null, null, null, null, 0.0],
            ['10.03.2026', '+ФЕ', 1000001234.0, 1.0, null, 1.0, 401.0, 'ДОСТАВЧИЦИ:Първи Доставчик ЕООД', 'РАЗХОДИ:602 Услуги', null, 1000.0, null, 1000.0],
            ['Обороти през периода', null, null, 1.0, null, null, null, null, null, null, 1000.0, null],
            ['Крайно салдо', null, null, null, null, null, null, null, null, null, null, null, 1000.0],

            ['703 - Приходи от продажби на услуги'],
            ['Начално салдо', null, null, null, null, null, null, null, null, null, null, null, 0.0],
            ['31.01.2026', '-ФЕ', 7001.0, null, 1.0, -1.0, 411.0, 'КЛИЕНТИ:Голям Клиент АД', 'ПРИХОДИ:703 Услуги', null, null, 5000.0, -5000.0],
            ['Обороти през периода', null, null, null, 1.0, null, null, null, null, null, null, 5000.0],
            ['Крайно салдо', null, null, null, null, null, null, null, null, null, null, null, -5000.0],

            [],
            ['Съставител/счетоводител/', null, null, null, null, null, null, null, 'Управител/представящ фирмата/'],
        ];

        return self::write($rows, 'ledger');
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private static function write(array $rows, string $name): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $cells) {
            foreach ($cells as $columnIndex => $value) {
                if ($value === null) {
                    continue;
                }

                $sheet->setCellValue([$columnIndex + 1, $rowIndex + 1], $value);
            }
        }

        $path = tempnam(sys_get_temp_dir(), "fixture-{$name}-").'.xls';
        (new Xls($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}
