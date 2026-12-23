<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sorting new parcels to riders by area, with a cover when a rider is away.
 *
 *   delivery_areas            the areas the city is divided into, and which
 *                             areas cover each when its own rider is away
 *   staff.delivery_area_id    the one area a rider holds now
 *   staff.is_relief_rider     holds none, and takes over for whoever is away
 *   rider_area_periods        who held which area when, so parcels a rider
 *                             delivered before moving still teach the old area
 *   parcel_sorting_settings   one row per company: is it on, the most parcels
 *                             a rider takes in a day, and the Slack post
 *   sorted_parcels            each new parcel, the rider it was sorted to and
 *                             why, and what came of calling the receiver
 *
 * Off until an admin switches it on. Nothing here writes to the DMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_areas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 120);
            // Place names typed by a person, for a place nobody has delivered to yet.
            $table->json('places')->nullable();
            // Areas whose riders take these parcels, first choice first. Empty
            // means the ones that have delivered here before.
            $table->json('cover_area_ids')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'delivery_areas_company_name_uniq');
        });

        Schema::table('staff', function (Blueprint $table) {
            $table->foreignUuid('delivery_area_id')->nullable()->constrained('delivery_areas')->nullOnDelete();
            $table->boolean('is_relief_rider')->default(false);
        });

        Schema::create('rider_area_periods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignUuid('area_id')->constrained('delivery_areas')->cascadeOnDelete();
            // Null: as far back as we know, for the first area a rider is given.
            $table->date('from_date')->nullable();
            // The last day, or null while they still hold it.
            $table->date('to_date')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'staff_id'], 'rider_area_periods_staff_idx');
        });

        Schema::create('parcel_sorting_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->unsignedSmallInteger('max_per_rider')->default(30);
            $table->boolean('slack_enabled')->default(false);
            $table->string('slack_channel_id', 32)->nullable();
            // On the company's clock.
            $table->string('slack_at', 5)->default('13:30');
            $table->date('slack_posted_on')->nullable();
            $table->dateTime('run_requested_at')->nullable();
            $table->dateTime('last_run_at')->nullable();
            $table->string('last_run_note', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('sorted_parcels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('tracking', 64);
            $table->string('dms_url', 500)->nullable();
            $table->string('dms_status', 60)->nullable();
            $table->string('vendor_name')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone', 60)->nullable();
            $table->text('customer_address')->nullable();
            $table->decimal('amount', 14, 2)->nullable();
            $table->date('booked_on')->nullable();
            // The day this sorting is for.
            $table->date('sorted_for');
            $table->foreignUuid('area_id')->nullable()->constrained('delivery_areas')->nullOnDelete();
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            // home, cover, wait or person. See LoadPlanner.
            $table->string('result', 12);
            $table->string('reason', 500);
            $table->decimal('sureness', 4, 3)->default(0);
            $table->unsignedSmallInteger('days_waited')->default(0);
            // Set by hand: the sorter leaves these alone.
            $table->foreignUuid('chosen_by')->nullable()->constrained('users')->nullOnDelete();
            // Still waiting to go out, by the last read of the DMS.
            $table->boolean('is_open')->default(true);
            $table->string('call_result', 20)->nullable();
            $table->string('call_note', 500)->nullable();
            $table->dateTime('called_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'tracking'], 'sorted_parcels_company_tracking_uniq');
            $table->index(['company_id', 'is_open', 'sorted_for'], 'sorted_parcels_open_idx');
            $table->index(['staff_id', 'sorted_for'], 'sorted_parcels_staff_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sorted_parcels');
        Schema::dropIfExists('parcel_sorting_settings');
        Schema::dropIfExists('rider_area_periods');
        Schema::table('staff', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_area_id');
            $table->dropColumn('is_relief_rider');
        });
        Schema::dropIfExists('delivery_areas');
    }
};
