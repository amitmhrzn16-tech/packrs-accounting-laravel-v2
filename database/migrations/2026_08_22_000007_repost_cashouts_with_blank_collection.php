<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Replay settlements now that a blank collection figure no longer blocks the
 * charge legs.
 *
 * `collection_amount` is optional, and the COD Cashout page's own "Total COD
 * Payment" is `total_cod_payment` — so an operator filling in what that screen
 * shows never touches it. Requiring it meant the commonest shape (payment and
 * charges recorded, collection blank) posted income and no expense at all.
 *
 * Every settlement already mirrored under the old rule kept that shape, so
 * without this the fix reaches nothing anybody is looking at.
 */
return new class extends Migration
{
    public function up(): void
    {
        $names = Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->pluck('name')
            ->map(fn ($n) => mb_strtolower(trim((string) $n)))
            ->filter()
            ->all();

        if ($names === []) {
            return;
        }

        $mirror = app(CashoutMirror::class);

        CodCashout::withoutGlobalScopes()
            ->where('status', 'completed')
            ->orderBy('id')
            ->chunkById(200, function ($cashouts) use ($mirror, $names) {
                foreach ($cashouts as $cashout) {
                    if (in_array(mb_strtolower(trim((string) $cashout->vendor_name)), $names, true)) {
                        $mirror->reflect($cashout);
                    }
                }
            });
    }

    public function down(): void
    {
        // Rewritten in place from the courier's own record; nothing to restore.
    }
};
