<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rider self check-in/out + live GPS tracking. The existing `check_in` /
 * `check_out` time columns stay (HR's marking grid uses them); these add the
 * precise timestamps, the running distance, and the last-known location that
 * the rider portal writes and HR reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->timestamp('checked_in_at')->nullable()->after('check_out');
            $table->timestamp('checked_out_at')->nullable()->after('checked_in_at');
            // Running total accumulated from GPS pings between check-in and check-out.
            $table->decimal('distance_km', 8, 3)->default(0)->after('checked_out_at');
            $table->decimal('check_in_lat', 10, 7)->nullable()->after('distance_km');
            $table->decimal('check_in_lng', 10, 7)->nullable()->after('check_in_lat');
            // Last GPS fix received — powers HR's "last location" display.
            $table->decimal('last_lat', 10, 7)->nullable()->after('check_in_lng');
            $table->decimal('last_lng', 10, 7)->nullable()->after('last_lat');
            $table->timestamp('last_location_at')->nullable()->after('last_lng');
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropColumn([
                'checked_in_at', 'checked_out_at', 'distance_km',
                'check_in_lat', 'check_in_lng',
                'last_lat', 'last_lng', 'last_location_at',
            ]);
        });
    }
};
