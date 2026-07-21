<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per GPS fix the rider device reports between check-in and check-out.
 * `segment_km` is the haversine distance from the previous accepted fix, so the
 * attendance row's running `distance_km` is just the sum of these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_location_pings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignUuid('attendance_id')->constrained('attendances')->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->decimal('segment_km', 8, 3)->default(0);
            // Device-reported capture time (may lag when a background buffer flushes).
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['attendance_id', 'recorded_at']);
            $table->index(['company_id', 'staff_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_location_pings');
    }
};
