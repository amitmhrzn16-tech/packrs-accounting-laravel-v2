<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Predicting busy days, from how many parcels were booked on every past day.
 *
 *   dms_day_counts            one row a day, from the panel's own dashboard:
 *                             booked, and set ready for a valley rider
 *   dispatch_hour_counts      a night's sample of valley parcels: how many
 *                             reached each step in each hour, by place
 *   parcel_forecast_settings  one row per company. Off until an admin
 *                             switches it on
 *
 * Counts only: no parcel, vendor, receiver or address is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_day_counts', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('booked');
            $table->unsignedInteger('to_riders');
            $table->dateTime('read_at');

            $table->primary(['company_id', 'day'], 'dms_day_counts_primary');
        });

        Schema::create('dispatch_hour_counts', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // The day the parcels were booked. A day read has a row with step ''.
            $table->date('day');
            $table->string('step', 20);
            $table->unsignedTinyInteger('hour');
            // Where it went, or '' for an address that names no place we know.
            $table->string('place', 80);
            $table->unsignedInteger('parcels');

            $table->primary(['company_id', 'day', 'step', 'hour', 'place'], 'dispatch_hour_counts_primary');
        });

        Schema::create('parcel_forecast_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parcel_forecast_settings');
        Schema::dropIfExists('dispatch_hour_counts');
        Schema::dropIfExists('dms_day_counts');
    }
};
