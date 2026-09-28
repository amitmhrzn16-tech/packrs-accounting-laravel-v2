<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the day ended, alongside the check_in_lat/lng the rider tracking
 * already records. Checking out is now a thing office staff do at a place,
 * so the place is worth keeping — it is the only evidence of where somebody
 * was when the day was closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (! Schema::hasColumn('attendances', 'check_out_lat')) {
                $table->decimal('check_out_lat', 10, 7)->nullable()->after('check_in_lng');
                $table->decimal('check_out_lng', 10, 7)->nullable()->after('check_out_lat');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            foreach (['check_out_lat', 'check_out_lng'] as $column) {
                if (Schema::hasColumn('attendances', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
