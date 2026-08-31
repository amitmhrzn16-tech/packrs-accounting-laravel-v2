<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a vendor's shop holds that COD cashouts and the DMS can never tell us.
 *
 * ─── STILL NOT POSTINGS ─────────────────────────────────────────────────────
 * Same rule as vendor_shop_orders, and for the same reason: the shop runs its
 * own double-entry ledger over this data, in more detail than we hold. Copying
 * it into transactions or journals would give one business two sets of books
 * that disagree the first time somebody edits either.
 *
 * So these are REFERENCE tables, deliberately outside the ledger. They exist to
 * answer the questions neither system can answer alone:
 *
 *   purchases + suppliers  what the goods cost. COD tells us what a vendor
 *                          sold; nothing here or in the DMS knows what they
 *                          paid for it, so margin was unanswerable.
 *   stock                  what is left, and what it is worth — the
 *                          balance-sheet side of a vendor whose only visible
 *                          numbers were cash movements.
 *   journals + accounts    the shop's own postings and trial balance, so the
 *                          courier's view of a vendor can be reconciled
 *                          against the vendor's own books rather than guessed.
 *
 * Nothing here is allowed to reach a journal_entry or a transaction.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Every table is keyed on (company_id, vendor_id, <the shop's own id>). The
 * vendor comes from the connection, never from the payload — one shop's data
 * must never be able to land under another vendor.
 *
 * `raw` keeps the untouched row on every table. The shop's field names were
 * read off its source rather than a published spec, so when a mapping turns out
 * wrong the fix is a re-map of stored data, not a re-pull of history that may
 * no longer be reachable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_shop_suppliers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();

            // The shop's own primary key. Ours are UUIDs it has never seen.
            $table->string('external_id');

            $table->string('name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();

            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'vendor_id', 'external_id'], 'vendor_shop_suppliers_natural_key');
        });

        Schema::create('vendor_shop_purchases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();

            $table->string('external_id');
            $table->string('reference_no')->nullable();

            // The supplier as the shop identifies it, plus the name so a row
            // reads on its own before the supplier list has been pulled.
            $table->string('supplier_external_id')->nullable();
            $table->string('supplier_name')->nullable();

            $table->date('date')->nullable();
            $table->string('status')->nullable();
            $table->string('payment_status')->nullable();

            $table->decimal('total', 15, 2)->default(0);
            $table->integer('total_quantity')->default(0);
            $table->text('note')->nullable();

            // Names only. The shop's purchase lines carry variations, batches
            // and costs we do not model, and a half-copied line item is worse
            // than a list of what was bought.
            $table->json('product_names')->nullable();

            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'vendor_id', 'external_id'], 'vendor_shop_purchases_natural_key');
            $table->index(['company_id', 'date']);
        });

        Schema::create('vendor_shop_stock_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();

            // Product id and variation together: one product has a stock row
            // per variation, so the product id alone would collapse them.
            $table->string('external_id');

            $table->string('product_name')->nullable();
            $table->string('sku')->nullable();
            $table->string('variation_names')->nullable();
            $table->string('status')->nullable();

            $table->decimal('quantity', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('value_cost', 15, 2)->default(0);
            $table->decimal('value_retail', 15, 2)->default(0);

            // A quantity is true at a moment, unlike a purchase, which happened
            // on a date. Without this a stale row reads as current stock.
            $table->timestamp('captured_at')->nullable();

            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'vendor_id', 'external_id'], 'vendor_shop_stock_natural_key');
        });

        Schema::create('vendor_shop_journals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();

            $table->string('external_id');
            $table->string('reference')->nullable();
            $table->date('date')->nullable();
            $table->string('memo')->nullable();
            $table->decimal('amount', 15, 2)->default(0);

            // What raised the entry in the shop, e.g. "Order#1420". Null is a
            // hand-written entry, which is the one worth looking at.
            $table->string('source')->nullable();

            // The shop's own answer, carried rather than recomputed: an entry
            // it considers unbalanced is a fact about their ledger, and
            // deciding for them would hide it.
            $table->boolean('balanced')->default(true);

            // Debit/credit legs with account codes, as sent. Stored whole
            // because a leg only means anything alongside the others.
            $table->json('lines')->nullable();

            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'vendor_id', 'external_id'], 'vendor_shop_journals_natural_key');
            $table->index(['company_id', 'date']);
        });

        Schema::create('vendor_shop_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();

            // The shop's chart-of-accounts code — stable, unlike its row id,
            // and the thing a person reconciling actually quotes.
            $table->string('code');
            $table->string('name')->nullable();
            $table->string('type')->nullable();

            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            // Signed the way the account's normal balance runs, as the shop
            // computes it. Recomputing from debit/credit would need us to know
            // each account's normal side, which the trial balance does not send.
            $table->decimal('balance', 15, 2)->default(0);

            $table->timestamp('captured_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'vendor_id', 'code'], 'vendor_shop_accounts_natural_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_shop_accounts');
        Schema::dropIfExists('vendor_shop_journals');
        Schema::dropIfExists('vendor_shop_stock_items');
        Schema::dropIfExists('vendor_shop_purchases');
        Schema::dropIfExists('vendor_shop_suppliers');
    }
};
