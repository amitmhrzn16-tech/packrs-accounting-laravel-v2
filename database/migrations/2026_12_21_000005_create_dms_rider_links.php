<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A DMS rider name tied to a staff member by hand.
 *
 * The DMS and the staff list spell riders differently. Most are matched by
 * their words, but some can only be told apart by a person: two staff both
 * called "dipak rai", or "Mangranti Roshan" for "roshan magarati". A link set
 * on the Rider COD check page answers it once for every day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_rider_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('rider_key');
            $table->string('rider_name');
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'rider_key'], 'dms_rider_links_company_key_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dms_rider_links');
    }
};
