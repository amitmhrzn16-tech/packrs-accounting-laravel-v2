<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A second category, so a vendor-side company can post both halves of what a
 * delivery costs it.
 *
 * On the courier's books there is one posting: the commission it earns, income.
 * On a vendor shop's books there are two, and they go opposite ways —
 *
 *   COD collected     → INCOME   (it is the shop's sales revenue; the courier
 *                                 merely carried the cash)
 *   delivery charges  → EXPENSE  (what the shop pays the courier to carry it)
 *
 * `cod_category_id` keeps its meaning as the income side; this adds the expense
 * side. Nullable, because the courier side never needs it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->uuid('charge_category_id')->nullable()->after('cod_category_id');
            $table->foreign('charge_category_id')->references('id')->on('categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropForeign(['charge_category_id']);
            $table->dropColumn('charge_category_id');
        });
    }
};
