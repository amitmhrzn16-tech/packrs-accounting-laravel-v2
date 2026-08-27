<?php

use App\Support\CompanyFeature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives back Approve / Reject on COD Cashout to the people who run the books.
 *
 * Two gates stand between an admin and an approval, and they disagreed. The
 * page draws the buttons from the member's role in this company — a
 * company_admin sees them — while `feature:cod_cashout,approve` asks for a row
 * in company_user_modules naming that exact action. Where the row was never
 * written the admin got the buttons and a 403 on pressing them.
 *
 * Vendor portals escaped it: their logins are seeded from a role definition
 * (VendorPortalService::seedGrants), which writes every action the role may
 * hold, `approve` included. Grants for an ordinary company are ticked by hand
 * in Settings → Permissions, and a module ticked before Approve existed as a
 * separate action — or ticked without it — leaves no such row.
 *
 * Scoped to members who already hold COD Cashout: this restores an action on a
 * module that is theirs, it does not hand the module to anyone new. Roles whose
 * cap excludes `approve` (accountant, viewer) are skipped — `hasFeatureAccess`
 * intersects stored grants with the cap, so a row for them would authorize
 * nothing.
 *
 * Idempotent — relies on the unique key (company_id, user_id, module_key, action).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $granted = 0;

        DB::table('company_users')
            ->whereNotNull('role')
            ->where('role', '!=', '')
            ->orderBy('company_id')
            ->orderBy('user_id')
            ->each(function (object $cu) use ($now, &$granted): void {
                if (! in_array('approve', CompanyFeature::actionsForRole($cu->role), true)) {
                    return;
                }

                $holdsModule = DB::table('company_user_modules')
                    ->where('company_id', $cu->company_id)
                    ->where('user_id', $cu->user_id)
                    ->where('module_key', 'cod_cashout')
                    ->exists();

                if (! $holdsModule) {
                    return;
                }

                DB::table('company_user_modules')->updateOrInsert(
                    [
                        'company_id' => $cu->company_id,
                        'user_id' => $cu->user_id,
                        'module_key' => 'cod_cashout',
                        'action' => 'approve',
                    ],
                    [
                        'granted_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );

                $granted++;
            });

        info("grant_cod_cashout_approve_to_company_admins: {$granted} member(s) covered.");
    }

    public function down(): void
    {
        // Intentional no-op. Dropping the rows again would take Approve away
        // from admins who were meant to have it all along, and we cannot tell
        // the ones this migration added from the ones that were already there.
    }
};
