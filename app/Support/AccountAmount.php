<?php

namespace App\Support;

use stdClass;

/**
 * A debit and a credit figure belonging to one account.
 *
 * The same shape describes turnovers for a period and closing balances, so
 * aggregation helpers can be written once and used for both.
 */
final readonly class AccountAmount
{
    public function __construct(
        public string $code,
        public float $debit,
        public float $credit,
    ) {}

    /** Builds one from a grouped query row. */
    public static function fromRow(stdClass $row, string $codeKey = 'account_code'): self
    {
        return new self(
            (string) $row->{$codeKey},
            (float) $row->debit,
            (float) $row->credit,
        );
    }

    /** Net amount on the side the account naturally sits on. */
    public function on(string $side): float
    {
        return $side === 'C'
            ? $this->credit - $this->debit
            : $this->debit - $this->credit;
    }

    /**
     * One side only, ignoring whatever sits on the other.
     *
     * Used where the opposite side cannot be told apart from a closing entry,
     * which is the case in a trial balance. See {@see Turnovers}.
     */
    public function onlyOn(string $side): float
    {
        return $side === 'C' ? $this->credit : $this->debit;
    }
}
