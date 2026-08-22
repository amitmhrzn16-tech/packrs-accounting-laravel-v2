<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Replay settlements again, now that an unitemised deduction counts as a cost.
 *
 * The first replay only split cashouts whose charge columns added up exactly.
 * That left out the shape most settlements actually take — a collection and a
 * smaller payment with nothing filled in between — so a vendor still saw one
 * netted figure and no sign of what they had been charged.
 *
 * Same mechanism as before: `reflect()` is keyed on the cashout, so this
 * rewrites each copy in place, leaves an entry the vendor has approved alone,
 * and still refuses the one genuinely contradictory case.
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
