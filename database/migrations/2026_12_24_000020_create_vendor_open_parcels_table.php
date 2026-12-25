<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every parcel that was still open at the last evening read, and the day it was
 * first seen in the status it has now. The DMS list doesn't say since when, and
 * a vendor is told which parcels haven't moved for two days.
 *
 * Kept apart from dms_packages: that table feeds the books, and a parcel that
 * was cancelled after its own day keeps an old status there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_open_parcels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('package_number', 40);
            $table->string('vendor_key');
            $table->string('status', 100);
            $table->date('since');
            $table->timestamps();

            $table->unique(['company_id', 'package_number']);
            $table->index(['company_id', 'vendor_key']);
        });

        Schema::table('vendor_message_settings', function (Blueprint $table) {
            // The company's own dates. Without a read today, or two days after the
            // first one, nobody knows what is late.
            $table->date('open_read_on')->nullable();
            $table->date('open_first_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_message_settings', function (Blueprint $table) {
            $table->dropColumn(['open_read_on', 'open_first_on']);
        });
        Schema::dropIfExists('vendor_open_parcels');
    }
};
