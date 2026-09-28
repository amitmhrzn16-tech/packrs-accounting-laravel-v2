<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The wall clock a company keeps.
 *
 * The app runs on UTC, which is right for timestamps and wrong for everything
 * a person reads off a clock. A shift that starts at 10:00 starts at 10:00
 * where the office is, and a check-in stamped 04:15 because that is what UTC
 * said at the time is a check-in nobody can reconcile with their morning.
 *
 * Defaulted to Asia/Kathmandu, which is where these books are kept — the
 * currency is NPR, the fiscal year is Nepali and the dates render in BS. A
 * company elsewhere changes it in Settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'timezone')) {
                $table->string('timezone', 64)->default('Asia/Kathmandu')->after('locale');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'timezone')) {
                $table->dropColumn('timezone');
            }
        });
    }
};
