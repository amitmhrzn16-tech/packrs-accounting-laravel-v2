<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each COD settlement actually paid for, order by order.
 *
 * The figures were already being fetched and thrown away. Every settlement has
 * a CSV behind /codExport/{id} listing its orders with COD, charge and net, and
 * syncTransferDetails read all three and used only the order id — enough to mark
 * the order released, and nothing left to show anybody afterwards. A settlement
 * was a total with no statement behind it.
 *
 * Kept in their own table rather than written onto ncm_orders. These are NCM's
 * numbers for what it paid on a given date; an order's own figures are what the
 * order list said at sync time. Merging them would let one quietly overwrite the
 * other, and when a settlement and an order disagree that disagreement is the
 * thing worth seeing, not something to resolve by clobbering.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ncm_cod_transfer_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('ncm_cod_transfer_id')->constrained('ncm_cod_transfers')->cascadeOnDelete();
            // NCM's order id as the export gives it, '#' stripped. Kept as a
            // string and not a foreign key: a settlement may pay for an order
            // older than the history we ever pulled, and losing the line
            // because we never saw the order would understate the invoice.
            $table->string('ncm_order_id');
            $table->string('reference')->nullable();
            $table->string('customer_name')->nullable();
            $table->decimal('cod', 15, 2)->default(0);
            $table->decimal('charge', 15, 2)->default(0);
            $table->decimal('net', 15, 2)->default(0);
            $table->timestamps();

            // Re-detailing a settlement refreshes its lines instead of doubling
            // them, which is what keeps the invoice total honest.
            $table->unique(['ncm_cod_transfer_id', 'ncm_order_id'], 'ncm_cod_line_unique');
            $table->index(['company_id', 'ncm_order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ncm_cod_transfer_lines');
    }
};
