<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_cash_penalties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->date('missed_date');
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            // 1-based index of this miss within the period (1, 2, 3, ...).
            $table->unsignedInteger('miss_index');
            // Tier 1/2/3 — which threshold band this miss fell into.
            $table->unsignedTinyInteger('tier');
            $table->decimal('amount', 12, 2);
            $table->string('status')->default('active'); // active|waived
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'staff_id', 'missed_date'], 'dcp_unique_per_day');
            $table->index(['company_id', 'period_year', 'period_month'], 'dcp_period_idx');
            $table->index(['staff_id', 'period_year', 'period_month'], 'dcp_staff_period_idx');
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_cash_penalties');
    }
};
