<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two date filters left with no index to reach.
 *
 * Making a filter sargable only helps if there is an index behind it, so the
 * columns the rewrite touched were checked one at a time. Most already had
 * (company_id, <date>) — journal entries, invoices, bills, NCM orders, DMS
 * packages, COD transfers. Depreciation schedules filter on asset_id as well,
 * which their existing (asset_id, scheduled_date) serves exactly. These two did
 * not.
 *
 * stock_movements has (company_id, item_id, movement_date), and item_id is
 * optional on the stock screen — so a query without it can use the index for
 * company_id and then has to scan, because the date sits behind a column the
 * filter never names. A composite index is only usable left to right.
 *
 * exchange_orders had nothing on verified_at at all, while the verified list
 * filters a date range over it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->index(['company_id', 'movement_date'], 'stock_movements_company_date_idx');
        });

        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->index(['company_id', 'verified_at'], 'exchange_orders_company_verified_idx');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex('stock_movements_company_date_idx');
        });

        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->dropIndex('exchange_orders_company_verified_idx');
        });
    }
};
