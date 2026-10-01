<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index what the slow screens actually filter by.
 *
 * COD Cashout and Daily Cash are both read as "this company, these dates, this
 * status", and neither table had an index for it. The foreign key gives
 * company_id its own index, which on a courier whose rows are nearly all one
 * company narrows almost nothing — so every page load scanned the table and
 * sorted it, and did that again for each page of a hundred rows the screen
 * asked for in turn.
 *
 * `transactions` already had (company_id, date), which is why Expenses is slow
 * for a different reason: volume, not scanning.
 *
 * Adding an index changes no behaviour and no figure. It is only the difference
 * between reading the rows asked for and reading all of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->index(['company_id', 'date'], 'cod_cashouts_company_date_idx');
            // The approval screens filter on this, and pending is a small slice
            // of a large table — exactly the shape an index pays for.
            $table->index(['company_id', 'status'], 'cod_cashouts_company_status_idx');
        });

        Schema::table('daily_cash_payments', function (Blueprint $table) {
            $table->index(['company_id', 'date'], 'daily_cash_company_date_idx');
            $table->index(['company_id', 'status'], 'daily_cash_company_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->dropIndex('cod_cashouts_company_date_idx');
            $table->dropIndex('cod_cashouts_company_status_idx');
        });

        Schema::table('daily_cash_payments', function (Blueprint $table) {
            $table->dropIndex('daily_cash_company_date_idx');
            $table->dropIndex('daily_cash_company_status_idx');
        });
    }
};
