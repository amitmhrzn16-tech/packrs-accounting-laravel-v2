<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Days off per person, beside the hours they can already have, and what work on
 * a day off counts as. Null keeps somebody on the company's days off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            // ISO-8601 weekdays (1 Mon … 7 Sun), as on companies.
            $table->json('weekly_off_days')->nullable()->after('check_out_time');
        });
        Schema::table('companies', function (Blueprint $table) {
            // Off: a day off follows the same overtime rule as any other day.
            $table->boolean('overtime_all_on_off_days')->default(false)->after('overtime_mode');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('overtime_all_on_off_days'));
        Schema::table('staff', fn (Blueprint $table) => $table->dropColumn('weekly_off_days'));
    }
};
