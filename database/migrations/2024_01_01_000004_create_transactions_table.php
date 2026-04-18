<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->enum('type', ['income', 'expense']);
            $table->decimal('amount', 15, 2);
            $table->foreignUuid('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->text('particulars')->nullable();
            $table->date('date');
            $table->string('payment_method')->default('cash');
            $table->string('reference_no')->nullable();
            $table->string('attachment_url')->nullable();
            $table->boolean('is_reconciled')->default(false);
            $table->uuid('bank_account_id')->nullable();
            $table->uuid('bank_txn_id')->nullable();
            $table->foreignUuid('created_by_id')->constrained('users');
            $table->string('source')->default('manual');
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->timestamps();

            $table->index(['company_id', 'date']);
            $table->index(['company_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
