<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Extends the transactions.type ENUM to include 'cod_collection' — a
 * custodial/liability movement, distinct from real company income or
 * expense. Used to record cash a rider hands in on behalf of a vendor,
 * so the channel balance reflects the held cash without inflating P&L.
 */
return new class extends Migration {
    public function up(): void
    {
        // SQLite (used by the in-memory test suite) has no ENUM type and no
        // MODIFY COLUMN — values are just stored as TEXT, so the new value
        // works without any schema change. Only MySQL needs the ALTER.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE transactions MODIFY COLUMN type ENUM('income', 'expense', 'cod_collection') NOT NULL");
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
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE transactions MODIFY COLUMN type ENUM('income', 'expense') NOT NULL");
    }
};
