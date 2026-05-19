<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_payments', function (Blueprint $table) {
            $table->date('period_start')->nullable()->after('month');
            $table->date('period_end')->nullable()->after('period_start');
            // Index leads with period_end so MySQL doesn't promote it to the
            // staff_id FK's canonical index (which would block rollback).
            $table->index(['period_end', 'staff_id'], 'sp_period_end_staff_idx');
        });

        // Backfill existing rows: turn "YYYY-MM" into the first and last day
        // of that month so historical entries still participate in duplicate
        // checks. Done row-by-row so the migration works on both MySQL and
        // SQLite (used by the test suite).
        DB::table('salary_payments')
            ->whereNotNull('month')
            ->whereNull('period_start')
            ->orderBy('id')
            ->select('id', 'month')
            ->chunk(500, function ($rows) {
                foreach ($rows as $row) {
                    $start = $row->month . '-01';
                    $end = date('Y-m-d', strtotime("{$start} +1 month -1 day"));
                    DB::table('salary_payments')
                        ->where('id', $row->id)
                        ->update(['period_start' => $start, 'period_end' => $end]);
                }
            });
    }

    public function down(): void
    {
        // Dropping the columns auto-drops the composite index; an explicit
        // dropIndex first would trip MySQL's FK guard if it considers the
        // index canonical for the staff_id foreign key.
        Schema::table('salary_payments', function (Blueprint $table) {
            $table->dropColumn(['period_start', 'period_end']);
        });
    }
};
