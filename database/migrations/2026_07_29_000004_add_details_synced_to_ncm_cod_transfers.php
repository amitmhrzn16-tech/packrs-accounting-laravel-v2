<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each COD transfer has a per-order breakdown behind /codExport/{id} (CSV).
 * That is what marks individual orders released; the transfer row alone only
 * gives a batch total.
 *
 * Pulling it is one request per settlement and there are hundreds, so runs are
 * bounded and this records which have been detailed already.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ncm_cod_transfers', function (Blueprint $table) {
            $table->timestamp('details_synced_at')->nullable()->after('cod_cashout_id');
            $table->integer('orders_matched')->default(0)->after('details_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('ncm_cod_transfers', function (Blueprint $table) {
            $table->dropColumn(['details_synced_at', 'orders_matched']);
        });
    }
};
