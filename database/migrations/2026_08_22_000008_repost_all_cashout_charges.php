<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Replay settlements under the rule that refuses nothing.
 *
 * Every earlier version declined to split some shape or other — a blank
 * collection, or declared charges that did not reconcile with a recorded one —
 * and each refusal posted income with no expense beside it. Those settlements
 * are still sitting in vendors' books that way.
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
        // Rewritten in place from the courier's own record.
    }
};
