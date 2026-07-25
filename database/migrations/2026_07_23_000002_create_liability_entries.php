<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manually-tracked liabilities the company owes: money borrowed (loans) and
 * general payables. Outstanding entries surface on the Payables page. This is
 * a tracking register — it does not auto-post to the GL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('liability_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('type'); // loan_borrowed | payable
            $table->string('counterparty'); // lender / creditor name
            $table->decimal('amount', 15, 2);
            $table->date('date');
            $table->date('due_date')->nullable();
            $table->decimal('interest_rate', 8, 2)->nullable(); // % — loans only, optional
            $table->text('description')->nullable();
            $table->string('status')->default('outstanding'); // outstanding | paid | cancelled
            $table->decimal('paid_amount', 15, 2)->nullable();
            $table->date('paid_date')->nullable();
            $table->string('paid_payment_method')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liability_entries');
    }
};
