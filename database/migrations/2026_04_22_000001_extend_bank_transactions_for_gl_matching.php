<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('bank_transactions', 'matched_journal_line_id')) {
                $table->foreignId('matched_journal_line_id')->nullable()->constrained('journal_lines')->nullOnDelete();
                $table->index(['company_id', 'matched_journal_line_id']);
            }
            if (! Schema::hasColumn('bank_transactions', 'bank_account_id')) {
                $table->foreignUuid('bank_account_id')->nullable();
            }
            if (! Schema::hasColumn('bank_transactions', 'matched_at')) {
                $table->timestamp('matched_at')->nullable();
            }
        });

        Schema::table('bank_reconciliations', function (Blueprint $table) {
            if (! Schema::hasColumn('bank_reconciliations', 'book_balance')) {
                $table->decimal('book_balance', 20, 4)->default(0);
            }
            if (! Schema::hasColumn('bank_reconciliations', 'completed_at')) {
                $table->timestamp('completed_at')->nullable();
            }
            if (! Schema::hasColumn('bank_reconciliations', 'completed_by')) {
                $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('bank_reconciliations', 'notes')) {
                $table->text('notes')->nullable();
            }
        });
    }

    public function down(): void
    {
        // no-op: columns are additive and non-destructive; revert manually if needed.
    }
};
