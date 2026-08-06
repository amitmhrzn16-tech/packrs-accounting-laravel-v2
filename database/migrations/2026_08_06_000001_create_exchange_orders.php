<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange orders logged by riders in the field and verified by the office.
 *
 * A rider records the customer and vendor at pickup, photographs the item, and
 * the entry stays `pending` until someone in the company checks it. The code is
 * generated on save so the rider can quote it to the customer immediately.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // The rider who logged it. Kept even if they later leave.
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();

            // Quoted to the customer, so it is short and avoids characters that
            // are misread aloud or in handwriting (see ExchangeOrder::CODE_ALPHABET).
            $table->string('code', 20);

            $table->string('customer_name');
            $table->string('customer_phone', 40);
            $table->text('customer_address');
            $table->string('vendor_name');
            $table->text('notes')->nullable();

            $table->string('status')->default('pending');
            $table->text('review_comment')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();

            $table->timestamps();

            // The code is what people quote, so it must be unique per company.
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_orders');
    }
};
