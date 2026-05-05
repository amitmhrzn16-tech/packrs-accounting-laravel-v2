<?php

use App\Models\CodCashout;
use App\Models\Transaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds `source_id` to `transactions` so a row created as a side-effect
 * of another model (e.g. a COD-cashout's income-charges transaction) can
 * be addressed and cleaned up when the parent is deleted.
 *
 * Existing rows are backfilled by matching on (date, vendor_name in
 * particulars, source='cod_cashout') so historical COD cashouts also
 * cascade-delete cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'source_id')) {
                $table->uuid('source_id')->nullable()->after('source');
                $table->index(['source', 'source_id'], 'transactions_source_idx');
            }
        });

        // Backfill: for every COD cashout, find its sibling income txn
        // (created in the same DB transaction at create time) and stamp
        // source_id. Matches on date + vendor_name embedded in particulars
        // since that's the strongest historical signal we have.
        if (Schema::hasColumn('transactions', 'source_id')) {
            CodCashout::query()->chunkById(500, function ($cashouts) {
                foreach ($cashouts as $c) {
                    DB::table('transactions')
                        ->where('company_id', $c->company_id)
                        ->where('source', 'cod_cashout')
                        ->where('date', $c->date instanceof \DateTimeInterface ? $c->date->format('Y-m-d') : $c->date)
                        ->where('particulars', 'like', 'COD service charges — ' . ($c->vendor_name ?? '') . '%')
                        ->whereNull('source_id')
                        ->limit(1)
                        ->update(['source_id' => $c->id, 'updated_at' => now()]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'source_id')) {
                $table->dropIndex('transactions_source_idx');
                $table->dropColumn('source_id');
            }
        });
    }
};
