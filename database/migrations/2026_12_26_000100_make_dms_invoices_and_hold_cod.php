<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Making a vendor's DMS invoice from here, and keeping back part of its COD.
 *
 *   dms_invoice_requests   each time somebody pressed Generate, written before
 *                          the DMS is asked, so a lost answer leaves a trace
 *   dms_ready_vendors      what waits for an invoice at the vendors due now
 *   vendor_holds           COD kept back from one cashout, until it is
 *                          released into a cashout of its own
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_invoice_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('vendor_name');
            $table->json('parcels');
            // sent, made, or unsure when the DMS did not say.
            $table->string('state', 10);
            $table->string('number', 20)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'created_at'], 'dms_invoice_requests_company_day');
        });

        Schema::create('vendor_holds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('vendor_name');
            // No foreign keys: a deleted cashout must not take the record with it.
            $table->uuid('cod_cashout_id')->index();
            $table->uuid('released_cashout_id')->nullable()->index();
            $table->string('reference_no', 100)->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('reason');
            $table->date('held_on');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'cancelled_at'], 'vendor_holds_company_open');
        });

        // What the DMS would put on a vendor's invoice now: its Verified parcels,
        // read for the vendors whose invoice is due. Counts only, no customer.
        Schema::create('dms_ready_vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('vendor_name');
            $table->unsignedInteger('parcels');
            $table->decimal('cod', 15, 2);
            $table->decimal('charges', 15, 2);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'vendor_name'], 'dms_ready_vendors_company_vendor');
        });

        Schema::table('vendor_invoice_days', function (Blueprint $table) {
            // For a vendor with no usual weekday: how many days usually pass between two invoices.
            $table->unsignedSmallInteger('every_days')->nullable();
        });

        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->boolean('making_enabled')->default(false);
        });
        // Learnt from three months so far. The next reading learns from six.
        DB::table('cashout_invoice_settings')->update(['days_tried_at' => null, 'days_learnt_at' => null]);
    }

    public function down(): void
    {
        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->dropColumn('making_enabled');
        });
        Schema::table('vendor_invoice_days', function (Blueprint $table) {
            $table->dropColumn('every_days');
        });
        Schema::dropIfExists('dms_ready_vendors');
        Schema::dropIfExists('vendor_holds');
        Schema::dropIfExists('dms_invoice_requests');
    }
};
