<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which money bucket a vendor's COD income lands in.
 *
 * Vendor-side postings were hardcoded to `cash`, which is wrong for most shops:
 * the customer paid cash to a rider, but the shop never touched it — the courier
 * did, and settles later by bank transfer. Booking it as cash overstates the
 * till and leaves the bank reconciliation unable to find the money.
 *
 * The right bucket depends on how the vendor is actually paid, which only the
 * vendor knows, so it is a setting rather than a guess. It applies to both
 * halves of the same settlement — the COD income and the courier's delivery
 * charges — because they net off against each other in one payment.
 *
 * Defaults to `cash` so nothing changes for a company that never sets it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('cod_payment_method')->default('cash')->after('charge_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('cod_payment_method');
        });
    }
};
