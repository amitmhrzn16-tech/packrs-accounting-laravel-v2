<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who stopped sending, and what a vendor gets back for a month.
 *
 *   vendor_activity          one row per company: each vendor's last parcel and
 *                            parcels of some stretches, kept for marketing
 *   vendor_rebate_settings   the rebate amounts. Marketing reads and sets these
 *                            same rows, so there is no second copy to differ
 *   vendor_rebate_rates      a vendor with an amount of its own, or with none
 *   vendor_rebate_changes    who changed an amount, where, from what to what
 *   vendor_charge_months     a vendor's invoiced parcels and delivery charges
 *   vendor_rebates           an approved month, as it was on that day
 *
 * Nothing here touches the books, a cashout or the DMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_activity', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            // When the marketing site last asked. Nobody asking means nothing is read from the DMS.
            $table->dateTime('asked_at');
            // ever, before, month and week: the days each covers, when it was read, and a line per vendor.
            $table->json('stretches')->nullable();
            $table->dateTime('tried_at')->nullable();
            $table->string('problem', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_rebate_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // parcel: rupees for each parcel. percent: of the month's delivery charges.
            $table->string('unit', 10)->default('parcel');
            // [{from, rate}]: from this many parcels in the month, this much for all of them.
            $table->json('steps')->nullable();
            // Goes up with every change, so a page opened before it can't undo it.
            $table->unsignedInteger('version')->default(1);
            // month => {read_at, tried_at, wanted_at, problem}
            $table->json('readings')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_rebate_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('vendor_key');
            $table->string('vendor_name');
            $table->string('unit', 10);
            // Nought is a vendor that gets no rebate.
            $table->decimal('rate', 10, 2);
            $table->timestamps();

            $table->unique(['company_id', 'vendor_key']);
        });

        Schema::create('vendor_rebate_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('vendor_name')->nullable();
            $table->string('was', 500);
            $table->string('now', 500);
            $table->string('changed_by', 160);
            // accounting or marketing
            $table->string('changed_in', 12);
            $table->timestamp('created_at')->nullable();

            $table->index(['company_id', 'created_at']);
        });

        Schema::create('vendor_charge_months', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // The first day of the month its DMS invoices were made in.
            $table->date('month');
            $table->string('vendor_key');
            $table->string('vendor_name');
            $table->unsignedInteger('parcels');
            $table->decimal('inside_charge', 15, 2);
            $table->decimal('outside_charge', 15, 2);
            // [{number, issued_on, parcels, charges}]
            $table->json('invoices');
            $table->timestamps();

            $table->unique(['company_id', 'month', 'vendor_key'], 'vendor_charge_months_once');
        });

        Schema::create('vendor_rebates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('month');
            $table->string('vendor_key');
            $table->string('vendor_name');
            $table->unsignedInteger('parcels');
            $table->decimal('charges', 15, 2);
            $table->string('unit', 10);
            $table->decimal('rate', 10, 2);
            $table->decimal('amount', 15, 2);
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at');
            // How the vendor got it, in the team's own words. No entry is made from this.
            $table->date('given_on')->nullable();
            $table->string('given_note')->nullable();
            $table->foreignUuid('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'month', 'vendor_key'], 'vendor_rebates_once');
        });
    }

    public function down(): void
    {
        foreach (['vendor_rebates', 'vendor_charge_months', 'vendor_rebate_changes', 'vendor_rebate_rates', 'vendor_rebate_settings', 'vendor_activity'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
