<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fields to post loans to the ledger: the payment method the borrowed cash
 * landed in, and the journal entries created on borrow and on repayment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liability_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('liability_entries', 'payment_method')) {
                $table->string('payment_method')->nullable()->after('counterparty');
            }
            if (! Schema::hasColumn('liability_entries', 'journal_entry_id')) {
                $table->unsignedBigInteger('journal_entry_id')->nullable()->after('status');
            }
            if (! Schema::hasColumn('liability_entries', 'repay_journal_entry_id')) {
                $table->unsignedBigInteger('repay_journal_entry_id')->nullable()->after('journal_entry_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('liability_entries', function (Blueprint $table) {
            foreach (['payment_method', 'journal_entry_id', 'repay_journal_entry_id'] as $col) {
                if (Schema::hasColumn('liability_entries', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
