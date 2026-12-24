<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Practice for handing valley parcels to riders without a person.
 *
 * A row is a parcel the app would have given a rider, and which. Nothing here
 * reaches the DMS: the rider the team then chose, read back from the DMS,
 * says whether the app would have been right.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcel_sorting_settings', function (Blueprint $table) {
            // off | practice
            $table->string('dispatch_mode', 10)->default('off');
            $table->decimal('dispatch_sure', 3, 2)->default(0.95);
            $table->unsignedSmallInteger('dispatch_daily_limit')->default(20);
        });
        Schema::table('sorted_parcels', function (Blueprint $table) {
            // How many recent parcels to this place the sureness rests on.
            $table->unsignedInteger('seen')->default(0);
        });
        Schema::create('rider_dispatches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('tracking', 64);
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignUuid('area_id')->nullable()->constrained('delivery_areas')->nullOnDelete();
            $table->decimal('sureness', 4, 3);
            $table->date('day');
            $table->timestamps();

            $table->unique(['company_id', 'tracking'], 'rider_dispatches_company_tracking_uniq');
            $table->index(['company_id', 'day'], 'rider_dispatches_company_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_dispatches');
        Schema::table('sorted_parcels', fn (Blueprint $table) => $table->dropColumn('seen'));
        Schema::table('parcel_sorting_settings', fn (Blueprint $table) => $table->dropColumn(['dispatch_mode', 'dispatch_sure', 'dispatch_daily_limit']));
    }
};
