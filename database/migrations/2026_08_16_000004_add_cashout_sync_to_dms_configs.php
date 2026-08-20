<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Let the DMS sync draft the COD cashouts it already has the figures for.
 *
 * The sync knows exactly how much COD each vendor's parcels carried on a date —
 * it writes that to `dms_vendor_ledger_entries` — but the COD Cashout page was
 * a separate manual flow, so an operator re-typed numbers the system already
 * held.
 *
 * With this on, each sync maintains a PENDING `cod_cashouts` row per vendor per
 * date carrying the collected amount and our commission. It never fills in what
 * was actually paid and never completes a row: settling remains a human
 * decision, and a row an operator has touched is left alone from then on.
 *
 * Backfilled on for courier-side configs, which is the only side it means
 * anything on — a vendor shop doesn't cash out to itself. Off for everyone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->boolean('sync_cod_cashouts')->default(false)->after('post_transactions');
        });

        DB::table('dms_sync_configs')
            ->where('perspective', 'courier')
            ->update(['sync_cod_cashouts' => true]);
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('sync_cod_cashouts');
        });
    }
};
