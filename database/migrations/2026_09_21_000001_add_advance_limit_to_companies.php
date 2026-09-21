<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The outstanding-advance cap per staff member, moved out of a PHP constant
 * and onto the company so each one can set its own figure — or switch the
 * control off entirely.
 *
 * Defaults keep today's behaviour: on, at 7,000.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'advance_limit_enabled')) {
                $table->boolean('advance_limit_enabled')->default(true)->after('rider_parcel_rate');
            }
            if (! Schema::hasColumn('companies', 'advance_limit_amount')) {
                $table->decimal('advance_limit_amount', 15, 2)->default(7000)->after('advance_limit_enabled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            foreach (['advance_limit_enabled', 'advance_limit_amount'] as $column) {
                if (Schema::hasColumn('companies', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
