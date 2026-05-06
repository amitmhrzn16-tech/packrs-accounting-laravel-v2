<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_cash_penalty_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            // Timeframe over which misses are counted. Currently only "monthly"
            // is supported; column kept as string to allow future timeframes.
            $table->string('timeframe')->default('monthly');
            $table->unsignedInteger('tier1_count')->default(3);
            $table->decimal('tier1_amount', 12, 2)->default(100);
            $table->unsignedInteger('tier2_count')->default(2);
            $table->decimal('tier2_amount', 12, 2)->default(200);
            $table->decimal('tier3_amount', 12, 2)->default(500);
            $table->timestamps();

            $table->unique('company_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_cash_penalty_settings');
    }
};
