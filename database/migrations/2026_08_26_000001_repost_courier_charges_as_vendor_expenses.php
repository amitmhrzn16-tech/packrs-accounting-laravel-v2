<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Put the courier's charges back on the shops' books, as their expense.
 *
 * Two things had to be true at once and only one of them was, in either
 * direction:
 *
 *   • A shop's income should be its own sales, not the courier's payment
 *     re-read as revenue.
 *   • The courier's charges are the shop's delivery cost and belong in its
 *     expenses.
 *
 * `2026_08_24_000002` took the charges off entirely, which fixed the first and
 * broke the second. Before that, the double-counting guard withdrew the charge
 * legs alongside the income for any shop that posted its own COD sales, which
 * broke the second for exactly the shops with the best records.
 *
 * The mirror now posts the fee either way, and this replays the settlements
 * already on file so existing books match. `reflect()` is keyed on the cashout
 * and rewrites in place, so re-running is safe and nothing posts twice.
 *
 * A receipt the vendor has already approved is left as it is — the mirror
 * refuses to rewrite those, and this goes through the mirror rather than around
 * it so that rule still holds.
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
        // Nothing to undo: the entries are rewritten from the courier's own
        // record on every save, and the shape this replaces stated a delivery
        // cost of zero for shops that pay one.
    }
};
