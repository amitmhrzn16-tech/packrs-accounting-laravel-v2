<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bills for vendors whose COD does not cover their delivery charges.
 *
 *   vendor_bills              one bill, with its DMS invoices as they were
 *   dms_invoices.vendor_bill_id    which bill an invoice is on, so it is
 *                             never on two
 *   cashout_invoice_settings  a second switch, off, and when the DMS's COD
 *                             report was last read for it
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_bills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('bill_no', 30);
            $table->string('vendor_name');
            $table->date('billed_on');
            $table->decimal('amount', 15, 2);
            // The invoices and any added charge, as billed.
            $table->json('lines');
            // How it was closed. No foreign keys: when the income entry or the
            // cashout is deleted, the bill is open again.
            $table->uuid('transaction_id')->nullable()->index();
            $table->uuid('cod_cashout_id')->nullable()->index();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'bill_no'], 'vendor_bills_company_number');
        });

        Schema::table('dms_invoices', function (Blueprint $table) {
            $table->uuid('vendor_bill_id')->nullable()->index()->after('made_here');
        });

        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->boolean('bills_enabled')->default(false);
            $table->date('bills_from')->nullable();
            $table->timestamp('bills_tried_at')->nullable();
            $table->date('report_from')->nullable();
            $table->date('report_to')->nullable();
            $table->string('bills_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cashout_invoice_settings', function (Blueprint $table) {
            $table->dropColumn(['bills_enabled', 'bills_from', 'bills_tried_at', 'report_from', 'report_to', 'bills_note']);
        });
        Schema::table('dms_invoices', function (Blueprint $table) {
            $table->dropIndex(['vendor_bill_id']);
            $table->dropColumn('vendor_bill_id');
        });
        Schema::dropIfExists('vendor_bills');
    }
};
