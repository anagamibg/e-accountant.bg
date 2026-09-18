<?php

namespace Tests\Unit;

use App\Support\Period;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The years an upload form offers.
 *
 * One list, ending at today, so a new year appears by itself on 1 January
 * instead of waiting for somebody to notice it is missing.
 */
class SelectableYearsTest extends TestCase
{
    #[Test]
    public function the_list_runs_from_the_first_year_to_this_one(): void
    {
        Carbon::setTestNow('2026-09-20');
        config(['accounting.periods.first_year' => 2025]);

        $this->assertSame(
            [2026, 2025],
            Period::selectableYears(),
            'Newest first, from the portal’s first year up to today.',
        );

        $this->assertSame(2026, Period::latestSelectableYear());
    }

    #[Test]
    public function a_new_year_appears_on_the_first_of_january(): void
    {
        Carbon::setTestNow('2027-01-01');
        config(['accounting.periods.first_year' => 2025]);

        $this->assertSame([2027, 2026, 2025], Period::selectableYears());
    }

    /** Nothing ahead of today: both forms file work that has happened. */
    #[Test]
    public function the_list_never_reaches_into_the_future(): void
    {
        Carbon::setTestNow('2026-12-31');
        config(['accounting.periods.first_year' => 2025]);

        $this->assertSame(2026, Period::selectableYears()[0]);
    }

    /** A first year in the future would otherwise invert the range. */
    #[Test]
    public function a_first_year_that_has_not_arrived_yet_collapses_to_this_one(): void
    {
        Carbon::setTestNow('2026-09-20');
        config(['accounting.periods.first_year' => 2030]);

        $this->assertSame([2026], Period::selectableYears());
    }
}
