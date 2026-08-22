<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Re-mirror settled cashouts so existing ones split into income and expense.
 *
 * The mirror now posts a vendor's COD as their sales income and the courier's
 * charges as their expense, instead of one net figure. It runs on save, so it
 * only ever reached cashouts settled after it shipped — every settlement
 * already in the books kept its single uncategorised entry, which is exactly
 * the part a vendor looks at.
 *
 * Re-saving is the whole mechanism: `CashoutMirror::reflect` is keyed on the
 * cashout, so replaying a completed one rewrites its copy in place rather than
 * adding a second.
 *
 * ─── WHAT IS DELIBERATELY LEFT ALONE ────────────────────────────────────────
 * An entry the vendor has already approved. It is their record once approved,
 * and the mirror refuses to rewrite it — this replay respects the same rule by
 * going through the mirror rather than around it, so an approved receipt keeps
 * whatever the vendor signed off.
 *
 * A cashout that does not reconcile — gross minus charges not matching what was
 * paid — also stays a single net entry, by the same rule the mirror applies
 * live. Splitting figures that do not add up would state revenue the vendor
 * never earned.
 * ────────────────────────────────────────────────────────────────────────────
 */
return new class extends Migration
{
    public function up(): void
    {
        // Only vendors with a portal have books to mirror into. Reading the
        // names first keeps this to one pass over the cashouts that matter,
        // rather than every settlement the courier has ever made.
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
        // Nothing to undo: the entries are rewritten in place from the
        // courier's own record, and the previous single-figure form carries no
        // information the split does not.
    }
};
