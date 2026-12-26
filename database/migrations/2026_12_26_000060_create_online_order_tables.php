<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shop's online sales, read from its order sheet and its Fonepay mails.
 *
 *   online_order_settings  one row per company. Off until switched on
 *   online_orders          each order in the sheet, and where its COD stands
 *   online_payments        each Fonepay payment, whose it is, and its entry
 *
 * All three are this feature's own. No other table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_order_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->string('mode', 10)->default('off');
            $table->date('start_from')->nullable();
            $table->foreignUuid('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('payment_method')->nullable();
            // Whose name the entries carry: whoever switched it to live.
            $table->foreignUuid('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('token_hash', 64)->nullable()->unique();
            // Null until everything since start_from has been read once.
            $table->timestamp('full_read_at')->nullable();
            $table->timestamp('last_read_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->boolean('accept_short')->default(false);
            $table->timestamps();
        });

        Schema::create('online_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('tab', 60);
            // The same order has the same key wherever its row moves to.
            $table->string('order_key', 64);
            $table->unsignedInteger('sheet_row');
            $table->date('ordered_on')->nullable();
            $table->string('customer')->default('');
            // First and last three digits only, which is what Fonepay shows.
            $table->json('phone_ends')->nullable();
            $table->string('goods', 500)->default('');
            $table->decimal('online', 15, 2)->default(0);
            $table->decimal('cod', 15, 2)->default(0);
            $table->string('status', 100)->default('');
            $table->string('cod_state', 20)->nullable();
            $table->string('invoice_no', 40)->nullable();
            $table->timestamp('cod_paid_at')->nullable();
            $table->string('cod_paid_by', 20)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'order_key'], 'online_orders_key');
            $table->index(['company_id', 'ordered_on'], 'online_orders_day');
            $table->index(['company_id', 'invoice_no'], 'online_orders_invoice');
        });

        Schema::create('online_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('reference', 60);
            // Kathmandu's clock, as the customer saw it.
            $table->dateTime('paid_at');
            $table->decimal('amount', 15, 2);
            $table->string('payer', 30)->default('');
            $table->string('remark', 255)->default('');
            $table->foreignUuid('online_order_id')->nullable()->constrained('online_orders')->nullOnDelete();
            $table->boolean('sure')->default(false);
            $table->boolean('checked')->default(false);
            // No foreign key: an entry somebody deleted must leave its mark, or
            // the next reading would make it again.
            $table->uuid('transaction_id')->nullable()->index();
            // An entry already in the books, from the bank statement, that holds this money.
            $table->uuid('covered_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'reference'], 'online_payments_reference');
            $table->index(['company_id', 'paid_at'], 'online_payments_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_payments');
        Schema::dropIfExists('online_orders');
        Schema::dropIfExists('online_order_settings');
    }
};
