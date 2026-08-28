<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Take Approve / Reject on COD Cashout back off vendor portal logins.
 *
 * A portal's cashout rows are the courier's settlements copied over, and
 * CashoutMirror restamps each copy with the courier's status on every pass. So
 * the buttons decided nothing: Approve marked the vendor's own copy completed
 * until the next sync overwrote it, and Reject cancelled — on the vendor's
 * books only — a payment the courier was still making. Nothing crossed back to
 * the courier, who is the one who actually knows whether the money went out.
 *
 * They arrived from two directions. `seedGrants` withheld only `edit` and
 * `delete`, so every portal login was seeded with `approve`; and
 * 2026_08_27_000002 then handed `approve` to every company_admin holding the
 * module, which is what a portal login is on its own company. This clears both,
 * and PORTAL_WITHHELD now lists `approve` so a re-seed does not put it back.
 *
 * Scoped to the `cod_cashout` / `approve` rows of portal companies: a vendor
 * stays the admin of their own books, approving the expenses and receipts they
 * enter themselves — including the mirrored receipt on their Transactions page,
 * which lands pending and is where verifying a settlement really happens.
 *
 * Not a ceiling either. This clears a grant nobody asked for; an admin who does
 * want a particular portal member to hold it ticks it back on in Settings →
 * Permissions, and the route honours it from then on.
 *
 * A portal is identified the way Company::isVendorPortal() identifies one: a
 * vendor row pointing at it, or a DMS config keeping its books from the
 * vendor's side.
 */
return new class extends Migration
{
    public function up(): void
    {
        $portalIds = DB::table('vendors')
            ->whereNotNull('portal_company_id')
            ->pluck('portal_company_id')
            ->merge(
                DB::table('dms_sync_configs')
                    ->where('perspective', 'vendor')
                    ->pluck('company_id')
            )
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($portalIds === []) {
            return;
        }

        $removed = DB::table('company_user_modules')
            ->whereIn('company_id', $portalIds)
            ->where('module_key', 'cod_cashout')
            ->where('action', 'approve')
            ->delete();

        info("revoke_cod_cashout_approve_from_vendor_portals: {$removed} grant(s) removed across "
            .count($portalIds).' portal(s).');
    }

    public function down(): void
    {
        // Intentional no-op. Writing the rows back would re-grant in bulk what
        // this cleared, and we cannot tell a row somebody ticked deliberately
        // from one the earlier backfill wrote. Settings → Permissions is where
        // the exceptions belong.
    }
};
