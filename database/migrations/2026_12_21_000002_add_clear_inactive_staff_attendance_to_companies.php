<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Office Check-in → "Clear attendance and punches for inactive
 * staff and riders".
 *
 * Off by default, so nothing about attendance changes until an admin turns it
 * on. See App\Services\Hr\InactiveStaffAttendance for what it does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'clear_inactive_staff_attendance')) {
                $table->boolean('clear_inactive_staff_attendance')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'clear_inactive_staff_attendance')) {
                $table->dropColumn('clear_inactive_staff_attendance');
            }
        });
    }
};
