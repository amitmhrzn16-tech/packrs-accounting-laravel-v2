<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('payment_no', 32);
            $table->date('payment_date');
            $table->enum('party_type', ['customer', 'vendor']);
            $table->unsignedBigInteger('party_id');
            $table->enum('method', ['cash', 'bank_transfer', 'cheque', 'card', 'online', 'other'])->default('cash');
            $table->decimal('amount', 20, 4);
            $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
            $table->decimal('exchange_rate', 20, 10)->default(1);
            $table->foreignId('bank_account_id')->nullable();
            $table->string('reference_no', 100)->nullable();
            $table->text('memo')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'payment_no'], 'payments_company_no_unique');
            $table->index(['company_id', 'payment_date']);
            $table->index(['party_type', 'party_id']);
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->string('allocatable_type');
            $table->unsignedBigInteger('allocatable_id');
            $table->decimal('amount_applied', 20, 4);
            $table->timestamps();

            $table->index(['allocatable_type', 'allocatable_id'], 'payment_allocations_target_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
    }
};
