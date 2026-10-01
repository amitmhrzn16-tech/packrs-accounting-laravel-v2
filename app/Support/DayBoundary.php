<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Day boundaries for filtering a date column without disabling its index.
 *
 * The obvious filter, whereDate('date', '<=', $end), compiles to
 * date(`date`) <= ? — and a column wrapped in a function cannot be matched
 * against an index, so the query scans however many rows the company has. That
 * is why these lists stayed slow after (company_id, date) was added: the index
 * existed and the query could not reach it.
 *
 * A bare comparison is sargable but not portable. These columns are declared
 * DATE, which MySQL truncates to a pure date — but SQLite is dynamically typed
 * and keeps what Eloquent wrote, which is 'Y-m-d H:i:s'. So on SQLite
 * '2026-09-20 00:00:00' <= '2026-09-20' is false and the last day of every
 * range silently disappeared.
 *
 * An exclusive upper bound at the next midnight is correct on both: the stored
 * value is below it whether or not it carries a time, and the column is still
 * bare, so the index is still used.
 */
final class DayBoundary
{
    /**
     * The midnight after $day, as a Y-m-d string, for use as an exclusive
     * upper bound: where('date', '<', DayBoundary::after($end)).
     */
    public static function after(string $day): string
    {
        return CarbonImmutable::parse($day)->addDay()->toDateString();
    }
}
