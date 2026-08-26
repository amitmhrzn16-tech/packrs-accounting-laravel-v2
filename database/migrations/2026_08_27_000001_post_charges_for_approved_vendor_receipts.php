<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Post the courier's charges for receipts the vendor had already approved.
 *
 * The mirror returned as soon as it found an approved receipt, before it had
 * worked out the charges at all. So approving a settlement froze its charge
 * legs as well — including legs that had never been written — and every replay
 * since has skipped those settlements silently.
 *
 * The effect landed hardest on the vendors doing the right thing. Verifying
 * receipts is the whole point of the pending mode, and each verification sealed
 * off another settlement's charges, so a portal that kept up with its approvals
 * ended up showing a fraction of what the courier had charged it: lakhs on the
 * COD Cashout page against a fraction of that in expenses.
 *
 * `reflect()` now posts the charges either way and still refuses to rewrite the
 * approved receipt, so replaying corrects the expenses without touching a single
 * figure the vendor signed off.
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
                    if (! in_array(mb_strtolower(trim((string) $cashout->vendor_name)), $names, true)) {
                        continue;
                    }

                    $mirror->reflect($cashout);
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: this adds costs the shop genuinely bore and that
        // were missing only because of when the receipt happened to be
        // approved.
    }
};
