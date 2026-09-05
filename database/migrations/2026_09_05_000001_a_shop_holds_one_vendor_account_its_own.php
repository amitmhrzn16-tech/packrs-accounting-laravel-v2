<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A vendor-side connection is one vendor — itself.
 *
 * Vendor discovery imported the courier's entire vendor list onto every
 * connection, which on a shop's portal meant 43 accounts: itself and 42
 * competitors. Two things broke.
 *
 * Scoping. `scopingVendor()` needs a single identity to hand the panel's
 * `vendor=` filter, and 43 is no identity at all — so the fetch fell back to
 * asking for every vendor's parcels, which is what "it can see 62 packages
 * belonging to other vendors" was reporting.
 *
 * And the books. `ownVendorNames()` reads those rows to decide which parcels
 * belong to this company, so a shop holding 43 vendor accounts would book 43
 * vendors' COD as its own receivable — a number nobody would question until a
 * statement was reconciled.
 *
 * Surplus rows are switched off rather than deleted. They may carry a mapping
 * or a commission rate somebody set by hand, and an is_active flag is enough:
 * both scopingVendor() and ownVendorNames() read only the active ones. Where no
 * row matches the company's own name, the connection is left exactly as it is —
 * guessing which of 43 competitors is the shop would attach the wrong parcels
 * to real books.
 */
return new class extends Migration
{
    public function up(): void
    {
        $configs = DB::table('dms_sync_configs')
            ->where('perspective', 'vendor')
            ->get(['id', 'company_id']);

        foreach ($configs as $config) {
            $accounts = DB::table('dms_vendor_accounts')
                ->where('config_id', $config->id)
                ->where('is_active', true)
                ->get(['id', 'vendor_name', 'cashout_vendor_name']);

            if ($accounts->count() < 2) {
                continue;
            }

            $company = DB::table('companies')->where('id', $config->company_id)->value('name');
            $wanted = self::key($company);

            if ($wanted === '') {
                continue;
            }

            $mine = $accounts->first(fn ($a) => self::key($a->vendor_name) === $wanted
                || self::key($a->cashout_vendor_name) === $wanted);

            // Not found under the company's own name: leave the connection
            // alone rather than pick one of the others.
            if ($mine === null) {
                continue;
            }

            DB::table('dms_vendor_accounts')
                ->where('config_id', $config->id)
                ->where('id', '!=', $mine->id)
                ->update(['is_active' => false]);
        }
    }

    public function down(): void
    {
        // Not reversed. Switching 42 competitors back on for a shop would
        // restore the very claim this removed.
    }

    /** Mirrors App\Services\Dms\VendorName::key. */
    private static function key(?string $name): string
    {
        $name = trim((string) $name);
        $name = (string) preg_replace('/\s*\([^()]*\)\s*$/u', '', $name);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
};
