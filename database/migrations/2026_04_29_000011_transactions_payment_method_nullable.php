<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // COD cashout charge-revenue rows have no real payment method —
        // the cash that "earned" the charge is already held in the bucket
        // from the source daily cash collection. Allow null so the row can
        // contribute to P&L without polluting any method's balance.
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('payment_method')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('payment_method')->default('cash')->change();
        });
    }
};
