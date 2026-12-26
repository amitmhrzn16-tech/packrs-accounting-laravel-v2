<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Making a vendor's DMS invoice from here, and keeping back part of its COD.
 *
 *   dms_invoice_requests   each time somebody pressed Generate, written before
 *                          the DMS is asked, so a lost answer leaves a trace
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

        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->boolean('making_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->dropColumn('making_enabled');
        });
        Schema::dropIfExists('vendor_holds');
        Schema::dropIfExists('dms_invoice_requests');
    }
};
