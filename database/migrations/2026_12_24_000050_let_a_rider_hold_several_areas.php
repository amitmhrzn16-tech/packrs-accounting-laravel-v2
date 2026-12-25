<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A rider can hold several areas, and a year of parcels is counted by place.
 *
 * Who holds what is read from rider_area_periods from now on: the rows with no
 * last day. staff.delivery_area_id held one area only and is no longer read;
 * it stays until a later release, so the code before this one keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        $held = DB::table('rider_area_periods')->whereNull('to_date')->pluck('staff_id');
        foreach (DB::table('staff')->whereNotNull('delivery_area_id')->whereNotIn('id', $held)->get(['id', 'company_id', 'delivery_area_id']) as $s) {
            DB::table('rider_area_periods')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $s->company_id, 'staff_id' => $s->id,
                'area_id' => $s->delivery_area_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Counts only: no parcel, receiver or address is kept.
        Schema::create('delivery_place_days', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // The day the parcels were booked. Every day read has a row with
            // place '', for the addresses that name no place we know.
            $table->date('day');
            $table->string('place', 80);
            $table->unsignedInteger('parcels');
            $table->decimal('amount', 14, 2)->default(0);

            $table->primary(['company_id', 'day', 'place'], 'delivery_place_days_primary');
        });

        Schema::table('parcel_sorting_settings', function (Blueprint $table) {
            $table->boolean('count_year')->default(false);
            $table->string('count_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('parcel_sorting_settings', function (Blueprint $table) {
            $table->dropColumn(['count_year', 'count_note']);
        });
        Schema::dropIfExists('delivery_place_days');
    }
};
