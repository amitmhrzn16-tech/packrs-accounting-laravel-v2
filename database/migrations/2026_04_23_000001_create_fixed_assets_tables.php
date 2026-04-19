<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fixed_asset_categories')) {
            Schema::create('fixed_asset_categories', function (Blueprint $table) {
                $table->id();
                $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
                $table->string('name');
                $table->unsignedSmallInteger('default_useful_life_months')->default(60);
                $table->enum('default_method', ['straight_line', 'declining_balance'])->default('straight_line');
                $table->foreignId('asset_account_id')->nullable()->constrained('accounts')->nullOnDelete();
                $table->foreignId('accumulated_depreciation_account_id')->nullable();
                $table->foreignId('depreciation_expense_account_id')->nullable();
                $table->foreign('accumulated_depreciation_account_id', 'fa_cat_accum_dep_fk')->references('id')->on('accounts')->nullOnDelete();
                $table->foreign('depreciation_expense_account_id', 'fa_cat_dep_expense_fk')->references('id')->on('accounts')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['company_id', 'name'], 'fa_categories_company_name_unique');
            });
        }

        if (! Schema::hasTable('fixed_assets')) {
            Schema::create('fixed_assets', function (Blueprint $table) {
                $table->id();
                $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
                $table->foreignId('category_id')->nullable()->constrained('fixed_asset_categories')->nullOnDelete();
                $table->string('code', 40);
                $table->string('name');
                $table->date('acquisition_date');
                $table->decimal('acquisition_cost', 20, 4);
                $table->decimal('salvage_value', 20, 4)->default(0);
                $table->unsignedSmallInteger('useful_life_months')->default(60);
                $table->enum('method', ['straight_line', 'declining_balance'])->default('straight_line');
                $table->date('in_service_date')->nullable();
                $table->decimal('current_book_value', 20, 4)->default(0);
                $table->decimal('accumulated_depreciation', 20, 4)->default(0);
                $table->timestamp('disposed_at')->nullable();
                $table->decimal('disposal_proceeds', 20, 4)->nullable();
                $table->foreignId('disposal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['company_id', 'code'], 'fixed_assets_company_code_unique');
                $table->index(['company_id', 'disposed_at']);
            });
        }

        if (! Schema::hasTable('depreciation_schedules')) {
            Schema::create('depreciation_schedules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('asset_id')->constrained('fixed_assets')->cascadeOnDelete();
                $table->foreignId('fiscal_period_id')->nullable()->constrained('fiscal_periods')->nullOnDelete();
                $table->date('scheduled_date');
                $table->decimal('amount', 20, 4);
                $table->decimal('book_value_after', 20, 4);
                $table->boolean('is_posted')->default(false);
                $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->timestamps();

                $table->index(['asset_id', 'scheduled_date']);
                $table->index(['asset_id', 'is_posted']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('depreciation_schedules');
        Schema::dropIfExists('fixed_assets');
        Schema::dropIfExists('fixed_asset_categories');
    }
};
