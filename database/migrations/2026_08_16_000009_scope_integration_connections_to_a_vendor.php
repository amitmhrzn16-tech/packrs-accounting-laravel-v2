<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let a connection speak for one vendor rather than a whole company.
 *
 * The vendor shop API serves a shop its own settlement statements. The data
 * lives in the courier's company — `cod_cashouts`, `dms_packages` — so the
 * connection belongs to the courier, but the caller is ABC Company and must
 * only ever see ABC's money.
 *
 * `vendor_id` is what makes the Bearer token answer "whose statements?".
 * Null keeps the existing behaviour: a company-wide connection, which is what
 * every current row is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->uuid('vendor_id')->nullable()->after('company_id');
            $table->foreign('vendor_id')->references('id')->on('vendors')->cascadeOnDelete();
            $table->index(['company_id', 'vendor_id']);
        });
    }

    public function down(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropForeign(['vendor_id']);
            $table->dropIndex(['company_id', 'vendor_id']);
            $table->dropColumn('vendor_id');
        });
    }
};
