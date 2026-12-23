<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the evening count found: every parcel once, with its vendor, the day it
 * was first counted and the day it was first counted as delivered.
 *
 * Kept apart from dms_packages, which feeds the books and so has only COD
 * parcels with a delivery date. The DMS writes no delivery date for a parcel
 * that Nepal Can Move delivered, and a prepaid parcel is no COD, so neither is
 * there, and a vendor's figures from it would be short.
 *
 * Takes the place of vendor_open_parcels, which held only the open ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('vendor_open_parcels');
        Schema::create('vendor_parcels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('package_number', 40);
            $table->string('vendor_key');
            $table->string('status', 100);
            // In this status since the count of that day.
            $table->date('since');
            // Still open at the last count.
            $table->boolean('is_open')->default(false);
            // Entered since the count before the one of that day.
            $table->date('new_on')->nullable();
            $table->date('delivered_on')->nullable();
            $table->decimal('cod', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'package_number']);
            $table->index(['company_id', 'vendor_key']);
        });

        Schema::table('vendor_message_settings', function (Blueprint $table) {
            $table->dropColumn(['open_read_on', 'open_first_on']);
        });
        Schema::table('vendor_message_settings', function (Blueprint $table) {
            // The company's own days: the first count, the last, and the one before that.
            $table->date('count_first_on')->nullable();
            $table->date('count_before_on')->nullable();
            $table->date('counted_on')->nullable();
            $table->dateTime('counted_at')->nullable();
            // Why no report may go out on the last count.
            $table->string('count_problem')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_message_settings', function (Blueprint $table) {
            $table->dropColumn(['count_first_on', 'count_before_on', 'counted_on', 'counted_at', 'count_problem']);
        });
        Schema::table('vendor_message_settings', function (Blueprint $table) {
            $table->date('open_read_on')->nullable();
            $table->date('open_first_on')->nullable();
        });
        Schema::dropIfExists('vendor_parcels');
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
    }
};
