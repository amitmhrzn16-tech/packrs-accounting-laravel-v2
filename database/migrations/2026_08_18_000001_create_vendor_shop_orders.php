<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders as a vendor's own shop system reports them.
 *
 * ─── WHY THIS IS NOT A POSTING ──────────────────────────────────────────────
 * The shop is the book of record for its own sales — it posts them to its own
 * ledger, with per-item detail, tax and discounts we will never hold. Booking
 * them again here would give one business two sets of books.
 *
 * So these rows are REFERENCE DATA, deliberately outside the ledger. They exist
 * for two things neither system can do alone:
 *
 *   1. the join. A settlement line carries `order_ref`; an order carries
 *      `package_number`. With both sides stored, a payment can be traced to the
 *      order that earned it — which nothing could do before.
 *   2. reconciliation. The shop says it dispatched N COD orders worth X; we
 *      know what was delivered and what we paid over. The gap is the answer.
 *
 * Nothing here is allowed to reach a journal or a transaction.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Keyed on (company_id, vendor_id, order_serial_no): the shop's own order
 * number, the one identifier both systems already agree on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_shop_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // Whose shop sent it. Resolved from the connection's token, never
            // from the payload — a shop must not be able to post as another.
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();

            $table->string('order_serial_no');

            // The shop's own words for these; stored as sent rather than
            // translated, because their meaning is the shop's to define.
            $table->string('order_type')->nullable();      // pos / delivery / pick_up
            $table->string('source')->nullable();
            $table->string('status')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('payment_status')->nullable();

            $table->date('order_date')->nullable();

            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount', 15, 2)->default(0);
            $table->decimal('tax', 15, 2)->default(0);
            $table->decimal('shipping_charge', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            // What the shop expects the courier to collect. Zero on a prepaid
            // or POS order, which is exactly what makes it worth storing.
            $table->decimal('cod_amount', 15, 2)->default(0);

            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();

            // The shop's link to our parcel. Its counterpart is
            // dms_packages.order_ref — either side may arrive first.
            $table->string('package_number')->nullable();

            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'vendor_id', 'order_serial_no'], 'vendor_shop_orders_natural_key');
            $table->index(['company_id', 'package_number']);
            $table->index(['company_id', 'order_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_shop_orders');
    }
};
