<?php

namespace Tests\Unit;

use App\Support\AccountAmount;
use App\Support\Turnovers;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The two rules for adding up turnovers, and the split by economic element.
 *
 * The split has to follow whichever rule its total follows, or the bars of a
 * breakdown would not add up to the card above them.
 */
class TurnoversTest extends TestCase
{
    #[Test]
    public function sub_accounts_and_analytic_levels_fold_onto_their_element(): void
    {
        // The same expense written three ways by three packages, plus wages
        // and a depreciation charge.
        $elements = $this->ledger([
            ['602/4', 1000.0, 0.0],
            ['6021', 250.0, 0.0],
            ['602', 150.0, 0.0],
            ['604/1', 3000.0, 0.0],
            ['603', 500.0, 0.0],
        ])->byElement(['60'], 'D');

        $this->assertSame(
            ['602' => 1400.0, '604' => 3000.0, '603' => 500.0],
            $elements,
        );
    }

    #[Test]
    public function the_elements_add_up_to_the_total_they_are_a_split_of(): void
    {
        $rows = $this->ledger([
            ['601', 120.0, 0.0],
            ['602/4', 1000.0, 20.0],
            ['604', 3000.0, 0.0],
            ['621', 45.0, 0.0],
            ['703', 0.0, 9000.0],
        ]);

        $prefixes = ['60', '62'];

        $this->assertSame(
            $rows->ofPrefixes($prefixes, 'D'),
            round(array_sum($rows->byElement($prefixes, 'D')), 2),
        );
    }

    #[Test]
    public function a_ledger_nets_the_two_sides_and_a_trial_balance_does_not(): void
    {
        // A credit on an expense account is a correction in the ledger, where
        // closing entries are already filtered out by the query, and could be
        // either in a trial balance, which has no contra accounts to tell
        // them apart by.
        $rows = [['602', 1000.0, 200.0]];

        $this->assertSame(
            ['602' => 800.0],
            $this->ledger($rows)->byElement(['60'], 'D'),
        );

        $this->assertSame(
            ['602' => 1000.0],
            $this->snapshot($rows)->byElement(['60'], 'D'),
        );
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float}>  $rows
     */
    private function ledger(array $rows): Turnovers
    {
        return Turnovers::fromLedger($this->amounts($rows));
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float}>  $rows
     */
    private function snapshot(array $rows): Turnovers
    {
        return Turnovers::fromSnapshot(
            collect($rows)->mapWithKeys(fn (array $row): array => [
                $row[0] => ['debit' => $row[1], 'credit' => $row[2], 'name' => null],
            ]),
        );
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float}>  $rows
     * @return Collection<int, AccountAmount>
     */
    private function amounts(array $rows): Collection
    {
        return collect($rows)->map(
            fn (array $row): AccountAmount => new AccountAmount($row[0], $row[1], $row[2]),
        );
    }
}
