<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which side of the delivery a company sits on.
 *
 * The DMS sync was built for the courier: it collects COD on a vendor's behalf,
 * owes that money onward, and takes a commission for the service. But a vendor
 * shop can be a company in this app too, connected to the same DMS with its own
 * credential — and from there every figure means the opposite thing.
 *
 *   courier (default)  COD held is a LIABILITY; commission is INCOME; riders
 *                      are our staff, so their collections reconcile.
 *   vendor             COD held is a RECEIVABLE from the courier; commission is
 *                      an EXPENSE; the riders are somebody else's, so there is
 *                      nothing to reconcile against.
 *
 * The ledger arithmetic is unchanged — `cod_collected − commission − cashout` is
 * the same outstanding figure either way. What differs is the balance-sheet side
 * it lands on and the type of transaction posted for it.
 *
 * Defaults to `courier` so every existing config keeps behaving exactly as it
 * did before this column existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('perspective')->default('courier')->after('auth_mode');
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('perspective');
        });
    }
};
