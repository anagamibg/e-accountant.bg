<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Turnovers for a period, together with the rule for reading their two sides.
 *
 * Where the figures come from changes how they must be added up:
 *
 *  - From the ledger, a posting carries its contra account, so closing
 *    entries are filtered out by the query. Everything left is real movement
 *    and a correction posted on the opposite side must reduce the figure, so
 *    the two sides are netted.
 *  - From a trial balance there are no contra accounts. Closing the year's
 *    revenue into the result appears there as a debit turnover on a revenue
 *    account, indistinguishable from a correction. Netting would cancel a
 *    December or full-year report down to nothing, so only the side the group
 *    naturally sits on is counted.
 *
 * Both rules give the same answer for any period without closing entries,
 * which is every period an accountant looks at during the year.
 *
 * `covers` is set when the figures span more than the period asked for: a
 * cumulative trial balance from January that nothing earlier can be
 * subtracted from. The screen then says which dates the figures are for,
 * rather than printing January-to-June under a heading that says June.
 */
final readonly class Turnovers
{
    /**
     * @param  Collection<int, AccountAmount>  $rows
     */
    public function __construct(
        public Collection $rows,
        public bool $netted,
        public ?Period $covers = null,
    ) {}

    /**
     * Turnovers taken from the chronological ledger.
     *
     * @param  Collection<int, AccountAmount>  $rows
     */
    public static function fromLedger(Collection $rows): self
    {
        return new self($rows, netted: true);
    }

    /**
     * Turnovers taken from a trial balance, keyed by account code.
     *
     * @param  Collection<string, array{debit: float, credit: float, name: string|null}>  $rows
     */
    public static function fromSnapshot(Collection $rows, ?Period $covers = null): self
    {
        return new self(
            $rows->map(fn (array $amounts, string $code): AccountAmount => new AccountAmount(
                $code, $amounts['debit'], $amounts['credit'],
            ))->values(),
            netted: false,
            covers: $covers,
        );
    }

    public function ofGroup(string $group): float
    {
        return $this->ofPrefixes(
            AccountGroups::prefixes($group),
            AccountGroups::naturalSide($group),
        );
    }

    /**
     * The same figure, split by economic element.
     *
     * Every sub-account and analytic level of 602 lands on one total, so the
     * reader sees what the money went on rather than which account it was
     * posted to. The split obeys the same rule as the total it adds up to,
     * which is why it lives here and not in a query.
     *
     * @param  array<int, string>  $prefixes
     * @return array<string, float>
     */
    public function byElement(array $prefixes, string $side): array
    {
        $totals = [];

        foreach ($this->rows as $row) {
            if (! AccountGroups::matches($row->code, $prefixes)) {
                continue;
            }

            $element = AccountGroups::element($row->code);
            $totals[$element] = ($totals[$element] ?? 0.0)
                + ($this->netted ? $row->on($side) : $row->onlyOn($side));
        }

        return array_map(static fn (float $total): float => round($total, 2), $totals);
    }

    /**
     * @param  array<int, string>  $prefixes
     */
    public function ofPrefixes(array $prefixes, string $side): float
    {
        $total = 0.0;

        foreach ($this->rows as $row) {
            if (! AccountGroups::matches($row->code, $prefixes)) {
                continue;
            }

            $total += $this->netted ? $row->on($side) : $row->onlyOn($side);
        }

        return round($total, 2);
    }
}
