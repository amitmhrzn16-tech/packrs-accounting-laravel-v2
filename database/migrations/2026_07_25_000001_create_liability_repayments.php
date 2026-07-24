<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Individual repayments against a liability_entry. A loan/payable can now be
 * settled in parts, and each part records its own amount, date and payment
 * method — so a repayment split across cash and bank attributes cash to the
 * right channel (the parent's single paid_payment_method couldn't). The
 * parent's paid_amount stays as the cached running total for display.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('liability_repayments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('liability_entry_id')->constrained('liability_entries')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('paid_date');
            $table->string('payment_method')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'payment_method']);
            $table->index('liability_entry_id');
        });

        // Backfill: every entry that already carried a paid_amount becomes one
        // repayment row, so payment-method balances (which now read this table)
        // still reflect past settlements instead of jumping.
        DB::table('liability_entries')
            ->whereNotNull('paid_amount')
            ->where('paid_amount', '>', 0)
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')
            ->each(function ($e) {
                DB::table('liability_repayments')->insert([
                    'id' => (string) Str::uuid(),
                    'company_id' => $e->company_id,
                    'liability_entry_id' => $e->id,
                    'amount' => $e->paid_amount,
                    'paid_date' => $e->paid_date ?: $e->date,
                    'payment_method' => $e->paid_payment_method,
                    'journal_entry_id' => $e->repay_journal_entry_id ?? null,
                    'created_by' => $e->created_by,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('liability_repayments');
    }
};
