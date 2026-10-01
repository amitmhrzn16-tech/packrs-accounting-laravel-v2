<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expense vouchers are filtered by date and had no index for it.
 *
 * The table was created with (company_id, status) and nothing on date, while
 * the list screen's own filter — and now its default window — is a date range.
 * The foreign key covers company_id alone, which on a courier whose rows are
 * nearly all one company narrows almost nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_vouchers', function (Blueprint $table) {
            $table->index(['company_id', 'date'], 'expense_vouchers_company_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('expense_vouchers', function (Blueprint $table) {
            $table->dropIndex('expense_vouchers_company_date_idx');
        });
    }
};
