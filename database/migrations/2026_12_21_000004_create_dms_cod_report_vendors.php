<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The DMS panel's COD report as it really is: one line per vendor.
 *
 * dms_cod_report_rows was built for one line per parcel, a layout guessed
 * before the report was seen. The panel's report is a summary per vendor for a
 * date range, so it gets its own table, keyed on the range and the vendor. The
 * old table is left in place untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_cod_report_vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->string('vendor_name');
            $table->string('vendor_key');
            $table->date('last_package_created_date')->nullable();

            $table->unsignedInteger('total_packages')->nullable();
            $table->unsignedInteger('total_cancelled_packages')->nullable();
            $table->unsignedInteger('total_ongoing_packages')->nullable();
            $table->unsignedInteger('total_left_for_invoice')->nullable();
            $table->unsignedInteger('total_invoiced_packages')->nullable();

            $table->decimal('total_release_cod_amount', 15, 2)->nullable();
            $table->decimal('total_ongoing_cod_amount', 15, 2)->nullable();
            $table->decimal('total_ready_to_bill_amount', 15, 2)->nullable();
            $table->decimal('total_invoiced_amount', 15, 2)->nullable();
            $table->decimal('total_delivery_charges_earned', 15, 2)->nullable();
            $table->decimal('total_pending_delivery_charges', 15, 2)->nullable();
            $table->decimal('total_actual_payment_to_be_collected', 15, 2)->nullable();

            $table->json('raw')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'from_date', 'to_date', 'vendor_key'], 'dms_cod_vendor_range_uniq');
            $table->index(['company_id', 'fetched_at'], 'dms_cod_vendor_fetched_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dms_cod_report_vendors');
    }
};
