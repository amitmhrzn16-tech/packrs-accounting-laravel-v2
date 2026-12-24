<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Past inside-valley parcels with the rider who took each, to learn areas from.
 *
 * The rider sync keeps what riders carry from the day it was switched on, and
 * a few days say little about a city. These are read once, for learning only:
 * they never count towards a rider's cash or their own parcel list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_lessons', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('tracking', 64);
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->string('address', 500);
            // The day the parcel was booked.
            $table->date('day');

            $table->primary(['company_id', 'tracking'], 'rider_lessons_primary');
            $table->index(['company_id', 'day'], 'rider_lessons_company_day_idx');
        });

        // One row for each rider and stretch of days already read.
        Schema::create('rider_lesson_reads', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('dms_rider', 20);
            $table->date('from_date');
            $table->date('to_date');

            $table->primary(['company_id', 'dms_rider', 'from_date', 'to_date'], 'rider_lesson_reads_primary');
        });

        Schema::table('parcel_sorting_settings', function (Blueprint $table) {
            $table->date('learn_from')->nullable();
            $table->date('learn_to')->nullable();
            $table->string('learn_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('parcel_sorting_settings', fn (Blueprint $table) => $table->dropColumn(['learn_from', 'learn_to', 'learn_note']));
        Schema::dropIfExists('rider_lesson_reads');
        Schema::dropIfExists('rider_lessons');
    }
};
