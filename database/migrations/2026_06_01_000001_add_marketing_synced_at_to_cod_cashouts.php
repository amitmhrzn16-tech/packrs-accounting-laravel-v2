<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks when a COD cashout was last successfully mirrored to the marketing
 * system (marketing.packrscourier.com.np). NULL = never delivered.
 *
 * The live "on approve" push (CodCashoutController::approve →
 * MarketingCashoutSync) stamps this only on a 2xx, leaving it NULL on any
 * failure so the cod-cashouts:sync-marketing sweep can resend the miss.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->timestamp('marketing_synced_at')->nullable()->after('approved_at');
            $table->index('marketing_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->dropIndex(['marketing_synced_at']);
            $table->dropColumn('marketing_synced_at');
        });
    }
};
