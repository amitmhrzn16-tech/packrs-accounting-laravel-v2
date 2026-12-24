<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Practice for giving outside-valley parcels to NCM without a person.
 *
 * A row is a parcel the app would have sent with NCM, and what the team did
 * with it since. Nothing here reaches the DMS or NCM.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcel_sorting_settings', function (Blueprint $table) {
            // off | practice
            $table->string('ncm_mode', 10)->default('off');
            $table->unsignedSmallInteger('ncm_daily_limit')->default(20);
            $table->string('ncm_note', 500)->nullable();
        });
        Schema::create('ncm_dispatches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('tracking', 64);
            $table->string('vendor_name')->nullable();
            $table->string('town', 120);
            $table->date('day');
            // Null while it waits. ncm, or other when it left some other way.
            $table->string('went', 10)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'tracking'], 'ncm_dispatches_company_tracking_uniq');
            $table->index(['company_id', 'day'], 'ncm_dispatches_company_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ncm_dispatches');
        Schema::table('parcel_sorting_settings', fn (Blueprint $table) => $table->dropColumn(['ncm_mode', 'ncm_daily_limit', 'ncm_note']));
    }
};
