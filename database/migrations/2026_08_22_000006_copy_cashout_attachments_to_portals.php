<?php

use App\Models\CodCashout;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Replay settlements so copies already in a portal gain their paperwork.
 *
 * Attachments are keyed on the row they were uploaded against, and a vendor's
 * copy is a different row in a different company — so every deposit slip and
 * signed statement stayed on the courier's side. The mirror copies them now,
 * but it only runs on save, so the settlements already sitting in portals would
 * have kept looking exactly as they did.
 *
 * `reflect()` is keyed on the cashout, so this rewrites in place and is safe to
 * re-run; attachment rows are matched on their stored path, so no file is
 * duplicated and no row is stacked.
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
        // The copies point at the courier's files and carry nothing of their
        // own; removing them would only take away what the vendor can see.
    }
};
