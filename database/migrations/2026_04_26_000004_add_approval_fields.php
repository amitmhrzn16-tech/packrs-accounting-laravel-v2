<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = [
        'transactions',
        'advance_payments',
        'daily_cash_payments',
        'cod_cashouts',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table)) continue;
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'approved_by')) {
                    $t->foreignUuid('approved_by')->nullable()->after('status')
                        ->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn($table, 'approved_at')) {
                    $t->timestamp('approved_at')->nullable()->after('approved_by');
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table)) continue;
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (Schema::hasColumn($table, 'approved_by')) {
                    $t->dropConstrainedForeignId('approved_by');
                }
                if (Schema::hasColumn($table, 'approved_at')) {
                    $t->dropColumn('approved_at');
                }
            });
        }
    }
};
