<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Put the historical check-in and check-out times back on the office clock.
 *
 * Until #286 these were stamped from now() while the app kept UTC, so a rider
 * who started at ten in the morning in Kathmandu has 04:15 on their row. The
 * instant beside it — checked_in_at — was always right, because an instant has
 * no timezone problem.
 *
 * So this recomputes rather than shifts. Reading the local time back off the
 * stored instant is exact, needs no cutoff date, and is safe to run twice: a
 * row already correct recomputes to the value it already holds. Shifting
 * everything by 5 hours 45 minutes would have needed a date nobody can state
 * precisely, and would have broken again every row somebody had already fixed
 * by hand.
 *
 * Rows typed in by an admin carry no instant, so there is nothing to recompute
 * from and nothing here touches them — they were entered as wall-clock times in
 * the first place and are already right.
 *
 * The `date` column is deliberately left alone. A handful of rows opened
 * between midnight and 05:45 local may sit under the previous day, but moving
 * a date risks colliding with the unique (staff_id, date) index and merging two
 * real days into one. Worth a report and a human decision, not a sweep.
 */
return new class extends Migration
{
    public function up(): void
    {
        $zones = DB::table('companies')->pluck('timezone', 'id');

        DB::table('attendances')
            ->where(function ($q) {
                $q->whereNotNull('checked_in_at')->orWhereNotNull('checked_out_at');
            })
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($zones) {
                foreach ($rows as $row) {
                    $zone = $zones[$row->company_id] ?? 'Asia/Kathmandu';
                    $changes = [];

                    if ($row->checked_in_at) {
                        $local = Carbon::parse($row->checked_in_at, 'UTC')->setTimezone($zone)->format('H:i:s');
                        if ($local !== $row->check_in) {
                            $changes['check_in'] = $local;
                        }
                    }

                    if ($row->checked_out_at) {
                        $local = Carbon::parse($row->checked_out_at, 'UTC')->setTimezone($zone)->format('H:i:s');
                        if ($local !== $row->check_out) {
                            $changes['check_out'] = $local;
                        }
                    }

                    if ($changes) {
                        DB::table('attendances')->where('id', $row->id)->update($changes);
                    }
                }
            });
    }

    /**
     * Not reversed. Going back would mean re-stamping times in UTC — putting
     * back a figure that was wrong on purpose — and the instants these were
     * read from are still there for anyone who wants to derive either version.
     */
    public function down(): void {}
};
