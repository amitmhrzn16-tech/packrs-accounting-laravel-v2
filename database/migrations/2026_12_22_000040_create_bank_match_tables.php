<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a person confirmed about a bank statement line.
 *
 * `bank_transactions.matched_txn_id` can only point at an income or expense.
 * Most of a courier's statement is neither: it pays COD settlements, sometimes
 * two in one payment or one in two, and receives NCM transfers and deposits.
 *
 * So a match is a row of its own, holding any number of lines and any number
 * of entries. The entries themselves are not touched, now or on undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('bank_accounts')->cascadeOnDelete();
            $table->string('kind', 30);
            // What it was matched to, in words, as it read at the time.
            $table->string('label', 255);
            $table->decimal('bank_total', 15, 2);
            $table->decimal('entry_total', 15, 2);
            $table->decimal('difference', 15, 2)->default(0);
            // Why it was accepted although the amount or an earlier payment said otherwise.
            $table->string('note', 500)->nullable();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'bank_account_id']);
        });

        Schema::create('bank_match_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('bank_match_id')->constrained('bank_matches')->cascadeOnDelete();
            $table->string('entry_type', 30);
            $table->uuid('entry_id');

            $table->unique(['bank_match_id', 'entry_type', 'entry_id']);
            $table->index(['entry_type', 'entry_id']);
        });

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->foreignUuid('bank_match_id')->nullable()->constrained('bank_matches')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_match_id');
        });
        Schema::dropIfExists('bank_match_entries');
        Schema::dropIfExists('bank_matches');
    }
};
