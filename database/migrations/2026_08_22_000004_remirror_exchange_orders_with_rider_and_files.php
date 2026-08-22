<?php

use App\Models\Vendor;
use App\Services\Vendors\ExchangeOrderMirror;
use Illuminate\Database\Migrations\Migration;

/**
 * Replay verified exchanges so existing copies gain the rider and the photos.
 *
 * The mirror runs when an exchange is saved, so a copy already sitting in a
 * vendor's portal keeps whatever it was given at the time: no rider name, and
 * no attachments at all. Both are what the vendor opens the record to see —
 * who collected their goods, and the photograph proving it — so shipping the
 * change without this would leave every existing exchange looking unchanged.
 *
 * `backfillFor` goes through `reflect()`, which is keyed on the exchange code,
 * so replaying rewrites each copy in place rather than adding a second. It also
 * keeps the existing rule that an exchange which has lost its verification is
 * withdrawn rather than copied.
 */
return new class extends Migration
{
    public function up(): void
    {
        $mirror = app(ExchangeOrderMirror::class);

        Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->get()
            ->each(fn (Vendor $vendor) => $mirror->backfillFor($vendor));
    }

    public function down(): void
    {
        // Nothing to undo: the copies are rewritten from the courier's own
        // record, and the previous form carried strictly less.
    }
};
