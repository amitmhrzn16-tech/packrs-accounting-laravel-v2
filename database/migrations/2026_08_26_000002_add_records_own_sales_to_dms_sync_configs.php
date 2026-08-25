<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let a shop say it records its own sales.
 *
 * Whether the courier's payment is the shop's income depends on one thing: has
 * the shop already booked that sale itself? If it has, the payment settles a
 * receivable and counting it again states revenue at roughly twice what was
 * earned. If it has not, the settlement is the only record the money exists.
 *
 * Until now the only way to answer "yes" was to have posted a `dms_sales:` row
 * — which needs the vendor's own DMS credential and the sync actually running.
 * A shop that keeps its sales any other way, including typing them in, had no
 * way to say so, so the courier's figure went on being its income alongside its
 * own entries.
 *
 * Nullable rather than defaulted, because the three states are different:
 *   null  — nobody has said; fall back to looking for posted sales.
 *   true  — we record our own sales; the payment is not income.
 *   false — we do not; the cashout is the record of the money.
 *
 * The charges post as the shop's expense in every one of those cases. What the
 * courier kept is a delivery cost however the sale was recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->boolean('records_own_sales')->nullable()->after('post_transactions');
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('records_own_sales');
        });
    }
};
