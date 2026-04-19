<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contra_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('date');
            $table->string('reference')->nullable();
            $table->foreignUuid('from_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->foreignUuid('to_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->decimal('amount', 20, 2);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contra_entries');
    }
};
