<?php

use App\Models\CodCashout;
use App\Models\Transaction;
use App\Models\Vendor;
use Illuminate\Database\Migrations\Migration;

/**
 * Take the courier's charges back out of every shop's income and expense.
 *
 * The mirror used to post a settlement as two entries — the gross collection as
 * the shop's income, each courier charge as the shop's expense. It netted to
 * the right profit, but it filled a shop's books with figures nobody at that
 * shop entered, from a document they cannot edit, so their P&L read as a report
 * on the courier's fees rather than on their own trade.
 *
 * The mirror now posts one entry for the money that arrived. This brings the
 * settlements already on file into that shape: the charge legs go, and the
 * income row is restated from gross to net.
 *
 * ─── WHY THIS REWRITES APPROVED ENTRIES ─────────────────────────────────────
 * The mirror refuses to touch an entry the vendor has approved, and that rule
 * is right for the courier editing its own record behind the vendor's back.
 * This is not that. Dropping the expense leg while leaving the income at gross
 * would overstate every affected shop's profit by exactly the fees they paid —
 * so the two halves have to move together, whatever state either is in.
 * Approval status itself is untouched: nothing a vendor signed off becomes
 * unapproved.
 * ────────────────────────────────────────────────────────────────────────────
 */
return new class extends Migration
{
    public function up(): void
    {
        $portals = Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->pluck('portal_company_id')
            ->unique()
            ->values();

        if ($portals->isEmpty()) {
            return;
        }

        // The charge legs, whatever shape they were written in: one row per
        // charge (`…:charges:commission`) and the older lumped `…:charges`.
        Transaction::withoutGlobalScopes()
            ->whereIn('company_id', $portals)
            ->where('source', 'courier_cashout')
            ->where('reference_no', 'like', '%:charges%')
            ->delete();

        $names = Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->pluck('portal_company_id', 'name');

        CodCashout::withoutGlobalScopes()
            ->where('status', 'completed')
            ->orderBy('id')
            ->chunkById(200, function ($cashouts) use ($names) {
                foreach ($cashouts as $cashout) {
                    $portalId = $this->portalFor($names, (string) $cashout->vendor_name);

                    if (! $portalId) {
                        continue;
                    }

                    $net = round(abs((float) $cashout->total_cod_payment ?: (float) $cashout->cashout_amount), 2);

                    if ($net < 0.01) {
                        continue;
                    }

                    Transaction::withoutGlobalScopes()
                        ->where('company_id', $portalId)
                        ->where('reference_no', "courier_cashout:{$cashout->id}")
                        ->update([
                            'amount' => $net,
                            'particulars' => 'COD received from courier'
                                ." · {$cashout->vendor_name}"
                                .($cashout->reference_no ? " · {$cashout->reference_no}" : ''),
                        ]);
                }
            });
    }

    /** Vendor names are matched the way the mirror matches them: trimmed, case-insensitively. */
    private function portalFor($names, string $vendorName): ?string
    {
        $needle = mb_strtolower(trim($vendorName));

        foreach ($names as $name => $portalId) {
            if (mb_strtolower(trim((string) $name)) === $needle) {
                return $portalId;
            }
        }

        return null;
    }

    public function down(): void
    {
        // Deliberately irreversible. The charges are still on the mirrored
        // cashout, which is where they belong; re-deriving ledger entries from
        // them is what this migration exists to undo.
    }
};
