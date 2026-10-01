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
    public static function after(string|\DateTimeInterface $day): string
    {
        return CarbonImmutable::parse($day)->addDay()->toDateString();
    }

    /**
     * $day reduced to a Y-m-d string, for use as an inclusive lower bound:
     * where('date', '>=', DayBoundary::day($from)).
     *
     * Anything carrying a time is cut back to its midnight, so a caller that
     * passes a Carbon, a full timestamp or an already-plain date all mean the
     * same day — and the bound stays a date, which is what keeps it comparable
     * against a DATE column on MySQL and against Eloquent's stored
     * 'Y-m-d H:i:s' on SQLite.
     */
    public static function day(string|\DateTimeInterface $day): string
    {
        return CarbonImmutable::parse($day)->toDateString();
    }
}
