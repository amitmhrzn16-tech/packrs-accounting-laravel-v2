<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Extends the transactions.type ENUM to include 'cod_collection' — a
 * custodial/liability movement, distinct from real company income or
 * expense. Used to record cash a rider hands in on behalf of a vendor,
 * so the channel balance reflects the held cash without inflating P&L.
 */
return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE transactions MODIFY COLUMN type ENUM('income', 'expense', 'cod_collection') NOT NULL");
        } else {
            // sqlite/others: drop the enum check constraint by widening to a
            // plain string. Allowed values are enforced in the controllers.
            Schema::table('transactions', function (Blueprint $table) {
                $table->string('type')->change();
            });
        }
    }

    public function down(): void
    {
        // Refuse to drop the value while any rows still use it — losing
        // the type silently would corrupt accounting state.
        $count = (int) DB::table('transactions')->where('type', 'cod_collection')->count();
        if ($count > 0) {
            throw new \RuntimeException(
                "Cannot remove cod_collection from type enum: {$count} transactions still use it. " .
                'Retag or delete those rows before rolling back this migration.'
            );
        }
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE transactions MODIFY COLUMN type ENUM('income', 'expense') NOT NULL");
        } else {
            Schema::table('transactions', function (Blueprint $table) {
                $table->string('type')->change();
            });
        }
    }
};
