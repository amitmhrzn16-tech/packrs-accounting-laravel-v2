<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NCM's COD settlements — the remittances it has actually paid out.
 *
 * This is the feed the reconciliation was missing. Order rows only ever carry
 * delivery statuses, so nothing could tell us what NCM had paid; the portal's
 * COD Transfers report can, and each row is one settlement batch.
 *
 * Also snapshots NCM's own pending figure, which is authoritative in a way the
 * locally-derived one never was: it nets returns and charges, and excludes what
 * has already been transferred.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ncm_cod_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // NCM's own batch reference, e.g. COD811485.
            $table->string('cod_id');
            $table->date('transfer_date');
            $table->integer('orders_count')->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            // Matched against a COD cashout on the books, when one lines up.
            $table->string('match_status')->default('unmatched');
            $table->uuid('cod_cashout_id')->nullable();
            $table->timestamps();

            // Re-running a date range must update in place, not duplicate.
            $table->unique(['company_id', 'cod_id']);
            $table->index(['company_id', 'transfer_date']);
        });

        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->decimal('pending_cod_amount', 15, 2)->nullable()->after('cod_release_alerted_at');
            $table->integer('pending_cod_orders')->nullable()->after('pending_cod_amount');
            $table->timestamp('pending_cod_fetched_at')->nullable()->after('pending_cod_orders');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ncm_cod_transfers');
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->dropColumn(['pending_cod_amount', 'pending_cod_orders', 'pending_cod_fetched_at']);
        });
    }
};
