<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The weekdays on which the DMS usually makes each vendor's invoice, learnt
 * from its last three months. Days a person sets on a vendor stay in
 * `vendors.payment_days` and win over these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_invoice_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('vendor_name');
            // {"Sunday": [11, 12]}: invoiced on 11 of the last 12 Sundays the DMS made invoices.
            $table->json('days');
            $table->unsignedInteger('invoices');
            $table->date('last_issued_on');
            $table->timestamps();

            $table->unique(['company_id', 'vendor_name'], 'vendor_invoice_days_company_vendor');
        });

        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->timestamp('days_tried_at')->nullable();
            $table->timestamp('days_learnt_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->dropColumn(['days_tried_at', 'days_learnt_at']);
        });
        Schema::dropIfExists('vendor_invoice_days');
    }
};
