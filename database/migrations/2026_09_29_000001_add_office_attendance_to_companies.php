<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the office is, when it opens and closes, and how much lateness it
 * tolerates.
 *
 * The pin lives here rather than in code because every company has its own —
 * and because an office that moves is a settings change, not a deploy. Nothing
 * is enforced until a pin is set: a company that never fills these in keeps
 * checking in exactly as it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'office_lat')) {
                // 7 decimal places is ~11mm at the equator — far finer than any
                // phone's GPS, so the stored pin is never the imprecise part.
                $table->decimal('office_lat', 10, 7)->nullable()->after('voucher_particulars');
                $table->decimal('office_lng', 10, 7)->nullable()->after('office_lat');
                // Generous by default: a phone indoors is regularly 50m out, and
                // a radius that fights GPS drift just teaches people to stand in
                // the car park.
                $table->unsignedSmallInteger('office_radius_m')->default(200)->after('office_lng');
                $table->unsignedSmallInteger('attendance_grace_minutes')->default(20)->after('office_radius_m');
                $table->time('default_check_in_time')->nullable()->after('attendance_grace_minutes');
                $table->time('default_check_out_time')->nullable()->after('default_check_in_time');
                // ISO-8601 weekdays that are not working days (1 Mon … 7 Sun).
                // Saturday by default, which is the weekend here. The nightly
                // absence sweep skips them, so nobody is marked absent for a day
                // the office was shut.
                $table->json('weekly_off_days')->nullable()->after('default_check_out_time');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            foreach ([
                'office_lat', 'office_lng', 'office_radius_m', 'attendance_grace_minutes',
                'default_check_in_time', 'default_check_out_time', 'weekly_off_days',
            ] as $column) {
                if (Schema::hasColumn('companies', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
