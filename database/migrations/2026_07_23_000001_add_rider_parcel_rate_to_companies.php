<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-company earning rate per delivered parcel, used by the rider
 * performance leaderboard (earnings = delivered × rate). Defaults to 100.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'rider_parcel_rate')) {
                $table->decimal('rider_parcel_rate', 15, 2)->default(100)->after('slack_modules');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'rider_parcel_rate')) {
                $table->dropColumn('rider_parcel_rate');
            }
        });
    }
};
