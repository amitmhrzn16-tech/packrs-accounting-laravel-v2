<?php

namespace Tests\Unit;

use App\Models\Transaction;
use Tests\TestCase;

/**
 * The date filters, and the two things that have to hold for 133 call sites to
 * be safely rewritten in terms of them.
 *
 * One: the SQL names the column bare, so a date index can serve it. That is the
 * entire point — whereDate() compiles to date(`col`) and an index cannot match
 * a column wrapped in a function.
 *
 * Two: they behave identically to the whereDate() they replace, at both ends of
 * a range and on a single day, which the feature tests check against real rows.
 * Here it is the SQL and the chaining: Eloquent forwards unknown methods to the
 * query builder, so these are checked to actually chain from a model and from
 * inside a when() closure rather than assumed to.
 */
class SargableDateFiltersTest extends TestCase
{
    private function sql(\Closure $build): string
    {
        return $build(Transaction::query()->withoutGlobalScope('company'))->toSql();
    }

    /** The whole reason these exist: no date() around the column. */
    public function test_the_column_is_named_bare_so_an_index_can_serve_it(): void
    {
        $sql = $this->sql(fn ($q) => $q->whereDateFrom('date', '2026-09-01'));

        $this->assertStringNotContainsStringIgnoringCase('date(', $sql);
        $this->assertStringContainsString('"date" >= ?', $sql);
    }

    public function test_an_upper_bound_is_exclusive_at_the_next_midnight(): void
    {
        $q = Transaction::query()->withoutGlobalScope('company')
            ->whereDateUpTo('date', '2026-09-20');

        $this->assertStringContainsString('"date" < ?', $q->toSql());
        $this->assertStringNotContainsStringIgnoringCase('date(', $q->toSql());
        // The bound itself — the day after, so the 20th is inside the range.
        $this->assertSame(['2026-09-21'], $q->getBindings());
    }

    public function test_a_single_day_is_two_bounds_and_not_an_equality(): void
    {
        $q = Transaction::query()->withoutGlobalScope('company')
            ->whereDateOn('date', '2026-09-20');

        $this->assertSame(['2026-09-20', '2026-09-21'], $q->getBindings());
        $this->assertStringNotContainsStringIgnoringCase('date(', $q->toSql());
    }

    public function test_a_lower_bound_keeps_the_day_itself(): void
    {
        $q = Transaction::query()->withoutGlobalScope('company')
            ->whereDateFrom('date', '2026-09-20');

        $this->assertSame(['2026-09-20'], $q->getBindings());
    }

    public function test_before_and_after_exclude_the_day_named(): void
    {
        $before = Transaction::query()->withoutGlobalScope('company')
            ->whereDateBefore('date', '2026-09-20');
        $after = Transaction::query()->withoutGlobalScope('company')
            ->whereDateAfter('date', '2026-09-20');

        $this->assertSame(['2026-09-20'], $before->getBindings());
        $this->assertStringContainsString('"date" < ?', $before->toSql());

        $this->assertSame(['2026-09-21'], $after->getBindings());
        $this->assertStringContainsString('"date" >= ?', $after->toSql());
    }

    /**
     * A value carrying a time is cut back to its day.
     *
     * Several call sites pass now(), a Carbon, or a stored timestamp rather
     * than a plain string, and whereDate() took the date part of whatever it
     * was given. These have to do the same or those sites change meaning.
     */
    public function test_a_timestamp_is_reduced_to_its_day(): void
    {
        $q = Transaction::query()->withoutGlobalScope('company')
            ->whereDateOn('date', '2026-09-20 17:42:11');

        $this->assertSame(['2026-09-20', '2026-09-21'], $q->getBindings());
    }

    public function test_a_carbon_instance_works_as_well_as_a_string(): void
    {
        $q = Transaction::query()->withoutGlobalScope('company')
            ->whereDateFrom('date', now()->setDate(2026, 9, 20)->startOfDay());

        $this->assertSame(['2026-09-20'], $q->getBindings());
    }

    /** Month and year ends, where addDay is the part that can go wrong. */
    public function test_the_bound_crosses_month_and_year_ends(): void
    {
        $month = Transaction::query()->withoutGlobalScope('company')
            ->whereDateUpTo('date', '2026-09-30');
        $year = Transaction::query()->withoutGlobalScope('company')
            ->whereDateUpTo('date', '2026-12-31');

        $this->assertSame(['2026-10-01'], $month->getBindings());
        $this->assertSame(['2027-01-01'], $year->getBindings());
    }

    /** A table-qualified column stays qualified — several call sites join. */
    public function test_a_qualified_column_is_preserved(): void
    {
        $sql = $this->sql(fn ($q) => $q->whereDateFrom('transactions.date', '2026-09-01'));

        $this->assertStringContainsString('"transactions"."date" >= ?', $sql);
    }

    /**
     * Chaining, which is the mechanism everything else rests on. Eloquent's
     * __call forwards to the query builder and returns the Eloquent builder, so
     * a macro has to be usable mid-chain and not just as the last call.
     */
    public function test_it_chains_from_a_model_in_the_middle_of_a_query(): void
    {
        $q = Transaction::query()->withoutGlobalScope('company')
            ->where('type', 'expense')
            ->whereDateFrom('date', '2026-09-01')
            ->whereDateUpTo('date', '2026-09-30')
            ->orderBy('date');

        $this->assertSame(['expense', '2026-09-01', '2026-10-01'], $q->getBindings());
    }

    /** And inside a when() closure, which is how most call sites are written. */
    public function test_it_works_inside_a_when_closure(): void
    {
        $from = '2026-09-01';
        $q = Transaction::query()->withoutGlobalScope('company')
            ->when($from, fn ($w) => $w->whereDateFrom('date', $from))
            ->when(null, fn ($w) => $w->whereDateUpTo('date', 'never'));

        $this->assertSame(['2026-09-01'], $q->getBindings());
        $this->assertStringNotContainsStringIgnoringCase('date(', $q->toSql());
    }

    /** And nested inside a where() group, used for the or-clauses. */
    public function test_it_works_inside_a_nested_where_group(): void
    {
        $q = Transaction::query()->withoutGlobalScope('company')
            ->where(fn ($w) => $w->whereDateFrom('date', '2026-09-01')->orWhere('type', 'income'));

        $this->assertSame(['2026-09-01', 'income'], $q->getBindings());
        $this->assertStringNotContainsStringIgnoringCase('date(', $q->toSql());
    }
}
