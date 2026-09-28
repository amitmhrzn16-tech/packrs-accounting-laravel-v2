<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-person shift times, and the switch that says whether the office rules
 * apply to them at all.
 *
 * Riders work from wherever the parcels are, so they are exempt from the
 * geofence and the timing penalties. The switch rather than the position text
 * decides it: position is free text, and a field manager who keeps office
 * hours from a depot should be settable either way without renaming their job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            if (! Schema::hasColumn('staff', 'requires_office_checkin')) {
                $table->boolean('requires_office_checkin')->default(false)->after('position');
                $table->time('check_in_time')->nullable()->after('requires_office_checkin');
                $table->time('check_out_time')->nullable()->after('check_in_time');
            }
        });

        // Seed the switch from what the position already says, which is how the
        // rest of the app tells a rider from everybody else today. Anyone whose
        // position does not mention "rider" starts as office staff, and the
        // switch is there to correct the ones this gets wrong.
        DB::table('staff')
            ->where(function ($q) {
                $q->whereNull('position')->orWhere('position', 'not like', '%rider%');
            })
            ->update(['requires_office_checkin' => true]);
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            foreach (['requires_office_checkin', 'check_in_time', 'check_out_time'] as $column) {
                if (Schema::hasColumn('staff', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
