<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Allow a single COD cashout's net payout to be split across several payment
 * methods. When set, `payment_lines` holds [{payment_method, amount}, ...]
 * summing to `cashout_amount`, and the top-level `payment_method` is 'mixed'
 * — mirroring how daily_cash_payments stores mixed rider collections.
 * Single-method cashouts leave `payment_lines` null and keep working as-is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            if (! Schema::hasColumn('cod_cashouts', 'payment_lines')) {
                $table->json('payment_lines')->nullable()->after('payment_method');
            }
        });
    }

    public function down(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            if (Schema::hasColumn('cod_cashouts', 'payment_lines')) {
                $table->dropColumn('payment_lines');
            }
        });
    }
};
