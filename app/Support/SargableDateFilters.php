<?php

namespace App\Support;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Tests\Unit\SargableDateFiltersTest;

/**
 * Date filters that a date index can actually serve.
 *
 * `whereDate($col, '>=', $v)` compiles to `date(`col`) >= ?`, and a column
 * wrapped in a function cannot be matched against an index — so every list
 * filtered this way scanned its table however many rows the company had, with
 * (company_id, date) sitting there unusable. These compile to a bare comparison
 * on the column, which the index serves.
 *
 * ## Why these are equivalent, for DATE and DATETIME alike
 *
 * Writing it out, because the whole safety of replacing 133 call sites rests
 * on it and "it looked the same" is not a reason:
 *
 *   date(c) >= d   ⟺   c >= d           (d read as d 00:00:00)
 *   date(c) <= d   ⟺   c <  d + 1 day
 *   date(c) =  d   ⟺   c >= d AND c < d + 1 day
 *   date(c) <  d   ⟺   c <  d
 *   date(c) >  d   ⟺   c >= d + 1 day
 *
 * None of that depends on whether the column holds a date or a datetime: a
 * value is on day d exactly when it is at or after d's midnight and before the
 * next, which is what the bounds say. So the same rewrite is right for
 * `transactions.date` (a DATE) and for `created_at` (a TIMESTAMP), and the
 * upper bound is exclusive in both — which is also what makes it portable.
 *
 * ## The portability trap, which is why the upper bound is exclusive
 *
 * These columns are declared DATE and MySQL truncates them to a pure date, but
 * SQLite is dynamically typed and keeps the 'Y-m-d H:i:s' Eloquent wrote. So a
 * naive `c <= '2026-09-20'` drops the 20th on SQLite and keeps it on MySQL: the
 * tests run on one engine and production on the other, so a bug there is
 * invisible exactly where it matters. An exclusive bound at the next midnight
 * is correct on both, and ISO date strings compare correctly as strings, which
 * is what SQLite is really doing.
 *
 * ## Registered as query-builder macros
 *
 * Rather than 133 hand-written bounds. One place to be right, one place to
 * test, and each call site reads as what it means instead of as arithmetic.
 * Eloquent forwards unknown methods to the query builder and returns itself, so
 * these chain from a model, a relation and inside a `when()` closure alike —
 * which {@see SargableDateFiltersTest} checks rather than assumes.
 */
final class SargableDateFilters
{
    public static function register(): void
    {
        /** Rows on or after $value's day. */
        QueryBuilder::macro('whereDateFrom', function (string $column, $value) {
            /** @var QueryBuilder $this */
            return $this->where($column, '>=', DayBoundary::day($value));
        });

        /** Rows on or before $value's day — the day itself included. */
        QueryBuilder::macro('whereDateUpTo', function (string $column, $value) {
            /** @var QueryBuilder $this */
            return $this->where($column, '<', DayBoundary::after($value));
        });

        /** Rows falling on $value's day. */
        QueryBuilder::macro('whereDateOn', function (string $column, $value) {
            /** @var QueryBuilder $this */
            return $this->where($column, '>=', DayBoundary::day($value))
                ->where($column, '<', DayBoundary::after($value));
        });

        /** Rows strictly before $value's day. */
        QueryBuilder::macro('whereDateBefore', function (string $column, $value) {
            /** @var QueryBuilder $this */
            return $this->where($column, '<', DayBoundary::day($value));
        });

        /** Rows strictly after $value's day. */
        QueryBuilder::macro('whereDateAfter', function (string $column, $value) {
            /** @var QueryBuilder $this */
            return $this->where($column, '>=', DayBoundary::after($value));
        });
    }
}
