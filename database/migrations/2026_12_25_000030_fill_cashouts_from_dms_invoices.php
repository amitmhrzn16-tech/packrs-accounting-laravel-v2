<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COD cashouts filled from the DMS's own invoices.
 *
 *   dms_invoices              each vendor invoice as the DMS has it, and the
 *                             cashout that pays it
 *   cashout_invoice_settings  one row per company. Off until somebody who may
 *                             approve cashouts switches it on
 *
 * And on the cashout itself: more than one extra charge, each with its reason,
 * and a payment method that may be empty until somebody has chosen one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('number', 20);
            $table->string('vendor_name');
            $table->date('issued_on');
            $table->unsignedInteger('parcels')->default(0);
            $table->decimal('cod', 15, 2)->default(0);
            $table->decimal('pickup_charge', 15, 2)->default(0);
            $table->decimal('inside_charge', 15, 2)->default(0);
            $table->decimal('outside_charge', 15, 2)->default(0);
            $table->boolean('paid_in_dms')->default(false);
            // No foreign key: a cashout somebody deleted must leave its mark,
            // or the next reading would make it again.
            $table->uuid('cod_cashout_id')->nullable()->index();
            // True when this app made that cashout, false when the team did.
            $table->boolean('made_here')->default(false);
            $table->timestamp('gone_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number'], 'dms_invoices_company_number');
            $table->index(['company_id', 'issued_on'], 'dms_invoices_company_issued');
        });

        Schema::create('cashout_invoice_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->date('start_from')->nullable();
            $table->decimal('banking_charge', 10, 2)->default(10);
            $table->json('skip_vendors')->nullable();
            // Whose name the filled-in cashouts carry: whoever switched it on.
            $table->foreignUuid('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('last_tried_at')->nullable();
            $table->timestamp('last_read_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });

        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->json('extra_charges')->nullable()->after('additional_charges_label');
        });

        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->string('payment_method')->nullable()->default('bank')->change();
        });
    }

    public function down(): void
    {
        // The payment method stays nullable: an empty one could not go back.
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->dropColumn('extra_charges');
        });
        Schema::dropIfExists('cashout_invoice_settings');
        Schema::dropIfExists('dms_invoices');
    }
};
