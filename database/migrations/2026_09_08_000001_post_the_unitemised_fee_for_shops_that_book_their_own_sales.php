<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Replay settlements whose fee was never itemised.
 *
 * A shop that books its own COD sales has its cashout income withdrawn — the
 * payment settles a receivable rather than being revenue twice — and only its
 * charges post. That branch read the declared charge columns and nothing else,
 * while the path beside it also posts the gap between what was collected and
 * what was paid as an unitemised deduction.
 *
 * So a settlement of 25,000 collected against 23,500 paid, with the columns
 * left blank, posted no expense at all. The shop's income came from its own
 * records, its costs never got the courier's bill, and its margin read as if
 * shipping were free — which is the exact thing the comment beside that guard
 * warned about, in the branch that was doing it.
 *
 * The mirror computes both paths the same way now. This replays the settlements
 * already on file so existing books match. `reflect()` is keyed on the cashout
 * and rewrites in place: re-running is safe, nothing posts twice, and an entry
 * the vendor has already approved is left alone because this goes through the
 * mirror rather than around it.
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
            ->unique()
            ->all();

        if ($names === []) {
            return;
        }

        $mirror = app(CashoutMirror::class);

        CodCashout::withoutGlobalScopes()
            ->where('status', 'completed')
            ->whereIn(DB::raw('LOWER(TRIM(vendor_name))'), $names)
            ->orderBy('date')
            ->chunkById(200, function ($cashouts) use ($mirror) {
                foreach ($cashouts as $cashout) {
                    $mirror->reflect($cashout);
                }
            });
    }

    public function down(): void
    {
        // Not reversed. Taking a delivery cost back off a shop's books to
        // restore a margin that read as if shipping were free is not a repair.
    }
};
