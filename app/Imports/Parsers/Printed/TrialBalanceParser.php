<?php

namespace App\Imports\Parsers\Printed;

use App\Enums\ReportType;
use App\Enums\SourceSystem;
use App\Imports\Contracts\ReportParser;
use App\Imports\Support\Grid;
use App\Imports\Support\ParseResult;
use App\Imports\Support\ReportMeta;
use App\Imports\Support\Totals;
use App\Imports\Support\Value;
use Carbon\CarbonImmutable;

/**
 * A trial balance as it comes off the printer, rather than out of a export.
 *
 * Layout: a title naming the company, a line stating the period, a two-line
 * column head, one line per account and a closing "Общо:" line. Accounts are
 * printed with their analytic level attached — 401/1, 601/2/2 — and a long
 * account name wraps onto further lines that carry nothing else.
 *
 * What makes this parser different from a spreadsheet one is not the figures
 * but the wrapping: a printed line is not a row. Everything else is the work
 * of PdfReader, which hands over the same rectangular Grid a spreadsheet
 * would have produced.
 */
class TrialBalanceParser implements ReportParser
{
    /** Where the amounts sit once PdfReader has squared up the columns. */
    private const AMOUNTS = [
        'opening_debit' => 2,
        'opening_credit' => 3,
        'turnover_debit' => 4,
        'turnover_credit' => 5,
        'closing_debit' => 6,
        'closing_credit' => 7,
    ];

    public function source(): SourceSystem
    {
        return SourceSystem::Other;
    }

    public function type(): ReportType
    {
        return ReportType::TrialBalance;
    }

    public function supports(Grid $head): bool
    {
        if (preg_match('/оборотна\s+ведомост\s+на\s+\S/ui', $head->headText(4)) !== 1) {
            return false;
        }

        return $this->headerRow($head) !== null;
    }

    public function meta(Grid $head): ReportMeta
    {
        $text = $head->headText(4);
        $from = Value::date($this->capture($text, '/\bот\s+([\d.]{8,10})\b/ui'));
        $to = Value::date($this->capture($text, '/\bдо\s+([\d.]{8,10})\b/ui'));

        return new ReportMeta(
            source: $this->source(),
            type: $this->type(),
            companyName: $this->capture($text, '/оборотна\s+ведомост\s+на\s+(.+)/ui'),
            // A print-out carries no EIK, which the upload checks report as a
            // warning so the accountant confirms the company themselves.
            eik: null,
            periodFrom: $from,
            periodTo: $to,
            currency: $this->currency($to ?? $from),
            title: $this->capture($text, '/(оборотна\s+ведомост\s+на\s+.+)/ui'),
            currencyStated: false,
        );
    }

    public function parse(Grid $grid): ParseResult
    {
        $headerRow = $this->headerRow($grid) ?? 0;
        $totals = new Totals;

        /** @var array<int, array<string, mixed>> $rows */
        $rows = [];

        for ($line = $headerRow + 1; $line < $grid->rowCount(); $line++) {
            $code = $grid->text($line, 0);
            $label = $grid->text($line, 1);

            if (! $this->hasAmounts($grid, $line)) {
                // A line with no figures is the rest of the previous account's
                // name; anything else down there is a page number or the space
                // left for signatures.
                if ($code === null && $label !== null && $rows !== []) {
                    $last = count($rows) - 1;
                    $rows[$last]['account_name'] = trim(((string) $rows[$last]['account_name']).' '.$label);
                }

                continue;
            }

            if ($code === null) {
                if ($label !== null && mb_stripos($label, 'общо') !== false) {
                    $totals->set('report', $this->amounts($grid, $line));
                }

                continue;
            }

            if (! Value::isAccountCode($code)) {
                continue;
            }

            $rows[] = array_merge(
                [
                    'account_code' => $code,
                    'account_name' => $label,
                    'row_no' => count($rows),
                ],
                $this->amounts($grid, $line),
            );
        }

        return new ParseResult(
            meta: $this->meta($grid),
            rows: $rows,
            totals: $totals,
            headerMap: array_map(static fn (int $column): int => $column, self::AMOUNTS),
        );
    }

    /**
     * The line carrying the account column heads, or null when this is not
     * the report we think it is.
     */
    private function headerRow(Grid $grid): ?int
    {
        for ($row = 0; $row < min(12, $grid->rowCount()); $row++) {
            $text = mb_strtolower($grid->rowText($row));

            if (str_contains($text, 'номер') && str_contains($text, 'име')) {
                return $row;
            }
        }

        return null;
    }

    private function hasAmounts(Grid $grid, int $row): bool
    {
        foreach (self::AMOUNTS as $column) {
            if ($grid->text($row, $column) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, float>
     */
    private function amounts(Grid $grid, int $row): array
    {
        $amounts = [];

        foreach (self::AMOUNTS as $name => $column) {
            $amounts[$name] = Value::money($grid->cell($row, $column));
        }

        return $amounts;
    }

    /**
     * The currency a report that does not state one must be in.
     *
     * Bulgaria adopted the euro on 1 January 2026, so the period decides it.
     */
    private function currency(?CarbonImmutable $date): string
    {
        $changeover = CarbonImmutable::parse((string) config('accounting.euro_from', '2026-01-01'));

        return $date !== null && $date->lessThan($changeover) ? 'BGN' : 'EUR';
    }

    private function capture(string $subject, string $pattern): ?string
    {
        if (preg_match($pattern, $subject, $matches) !== 1) {
            return null;
        }

        return Value::text($matches[1]);
    }
}
