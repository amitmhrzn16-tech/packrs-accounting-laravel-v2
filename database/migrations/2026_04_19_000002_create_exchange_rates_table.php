<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_currency_id')->constrained('currencies')->cascadeOnDelete();
            $table->foreignId('to_currency_id')->constrained('currencies')->cascadeOnDelete();
            $table->decimal('rate', 20, 10);
            $table->date('rate_date');
            $table->string('source')->default('manual');
            $table->timestamps();

            $table->unique(['from_currency_id', 'to_currency_id', 'rate_date'], 'exchange_rates_pair_date_unique');
            $table->index(['from_currency_id', 'to_currency_id', 'rate_date'], 'exchange_rates_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
