<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name_en');
            $table->string('name_ne')->nullable();
            $table->enum('type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $table->enum('subtype', [
                'current_asset', 'non_current_asset',
                'current_liability', 'non_current_liability',
                'equity',
                'operating_revenue', 'other_revenue',
                'cost_of_sales', 'operating_expense', 'other_expense',
            ])->nullable();
            $table->enum('normal_balance', ['debit', 'credit']);
            $table->foreignId('parent_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('currency_id')->nullable()->constrained('currencies')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_control')->default(false);
            $table->enum('control_type', ['ar', 'ap', 'inventory', 'vat_input', 'vat_output', 'bank', 'cash'])->nullable();
            $table->text('description')->nullable();
            $table->decimal('opening_balance', 20, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code'], 'accounts_company_code_unique');
            $table->index(['company_id', 'type']);
            $table->index(['company_id', 'parent_id']);
            $table->index(['company_id', 'control_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
