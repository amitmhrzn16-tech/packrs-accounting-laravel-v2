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
 *   vendor_rebate_rates      the vendors that get a rebate, chosen by name, some with
 *                            amounts of their own. Nobody else gets one
 *   vendor_rebate_changes    who changed an amount, where, from what to what
 *   vendor_charge_months     a vendor's invoiced parcels and delivery charges
 *   vendor_rebate_parcels    those vendors' invoiced parcels, one by one, for a
 *                            rebate by kind of delivery and for the download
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
            // [{from, inside, branch, home}]: from this many parcels in the month, these amounts for
            // all of them. The first line's number is what a vendor needs to get a rebate at all.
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
            // No unit: it gets the amounts of the list. No number of parcels: it needs as many as the others.
            $table->string('unit', 10)->nullable();
            $table->unsignedInteger('from_parcels')->nullable();
            $table->decimal('inside', 10, 2)->nullable();
            $table->decimal('branch', 10, 2)->nullable();
            $table->decimal('home', 10, 2)->nullable();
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
            // [{number, issued_on, parcels, inside, outside, paid}]
            $table->json('invoices');
            // When its parcels were last looked for in the DMS's list, since these invoices were read.
            $table->dateTime('listed_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'month', 'vendor_key'], 'vendor_charge_months_once');
        });

        Schema::create('vendor_rebate_parcels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // The month of its invoice.
            $table->date('month');
            $table->string('vendor_key');
            $table->string('number', 40);
            // The parcel's own page in the DMS.
            $table->string('page', 20);
            $table->string('invoice', 40);
            $table->date('invoiced_on');
            // inside, branch or home, and outside until its page was read
            $table->string('kind', 10);
            $table->string('town')->nullable();
            $table->string('customer')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 500)->nullable();
            $table->decimal('cod', 15, 2)->default(0);
            $table->decimal('weight', 8, 2)->nullable();
            $table->date('created_on')->nullable();
            $table->dateTime('delivered_at')->nullable();
            // What the vendor was charged. Shared: the DMS has it for the invoice only, so each parcel has an equal part.
            $table->decimal('charge', 10, 2)->nullable();
            $table->boolean('charge_shared')->default(false);
            // False: on the invoice, but it came back. It doesn't count.
            $table->boolean('delivered')->default(true);
            $table->dateTime('read_at')->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'month', 'number'], 'vendor_rebate_parcels_once');
            $table->index(['company_id', 'month', 'vendor_key'], 'vendor_rebate_parcels_vendor');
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
            $table->unsignedInteger('minimum')->nullable();
            // kind of delivery => {parcels, charges, rate, rebate}
            $table->json('split');
            $table->decimal('amount', 15, 2);
            // The invoices' own totals on that day, to see whether they changed since.
            $table->unsignedInteger('invoiced');
            $table->decimal('invoiced_charges', 15, 2);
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
        foreach (['vendor_rebates', 'vendor_rebate_parcels', 'vendor_charge_months', 'vendor_rebate_changes', 'vendor_rebate_rates', 'vendor_rebate_settings', 'vendor_activity'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
