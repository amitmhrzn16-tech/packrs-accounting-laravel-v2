<?php

namespace Tests\Unit;

use App\Support\DayBoundary;
use PHPUnit\Framework\TestCase;

/**
 * The exclusive upper bound that keeps a date filter inclusive.
 *
 * Small enough to look obvious, and it is the thing standing between "the index
 * is used" and "the last day of every range disappears". Worth pinning.
 */
class DayBoundaryTest extends TestCase
{
    public function test_after_is_the_next_day(): void
    {
        $this->assertSame('2026-09-21', DayBoundary::after('2026-09-20'));
    }

    public function test_it_crosses_a_month_end(): void
    {
        $this->assertSame('2026-10-01', DayBoundary::after('2026-09-30'));
    }

    public function test_it_crosses_a_year_end(): void
    {
        $this->assertSame('2027-01-01', DayBoundary::after('2026-12-31'));
    }

    public function test_it_handles_a_leap_day(): void
    {
        $this->assertSame('2028-02-29', DayBoundary::after('2028-02-28'));
        $this->assertSame('2028-03-01', DayBoundary::after('2028-02-29'));
    }

    /**
     * A stored value carrying a time still falls below the bound. This is the
     * whole point: SQLite keeps '2026-09-20 00:00:00' in a column MySQL
     * truncates, and a plain '<= 2026-09-20' dropped it.
     */
    public function test_a_timestamped_value_sits_below_the_bound_for_its_own_day(): void
    {
        $bound = DayBoundary::after('2026-09-20');

        $this->assertTrue($bound > '2026-09-20 00:00:00');
        $this->assertTrue($bound > '2026-09-20 23:59:59');
        $this->assertFalse($bound > '2026-09-21 00:00:00');
    }

    public function test_a_value_that_already_carries_a_time_is_reduced_to_its_day(): void
    {
        $this->assertSame('2026-09-21', DayBoundary::after('2026-09-20 14:35:00'));
    }
}
