<?php

use App\Models\Company;
use App\Models\Vendor;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Database\Migrations\Migration;

/**
 * Re-grant existing portal logins now that COD Cashout approval is withheld.
 *
 * Grants are written once, when a vendor is given their login, so narrowing
 * PORTAL_WITHHELD only reaches vendors who don't have one yet — nobody who
 * currently holds the approve button. Every login handed out before this can
 * still approve and reject the courier's settlements on their mirrored copy.
 *
 * `seedGrants` clears and rewrites that user's rows for the portal, so this
 * re-reads the current rule and is safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        $service = app(VendorPortalService::class);

        Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->whereNotNull('portal_user_id')
            ->with('portalUser')
            ->get()
            ->each(function (Vendor $vendor) use ($service) {
                $portal = Company::find($vendor->portal_company_id);
                $user = $vendor->portalUser;

                if ($portal && $user) {
                    $service->seedGrants($portal, $user, 'company_admin');
                }
            });
    }

    /**
     * Deliberately empty. Down would mean handing the approve button back, and
     * the grants are rebuilt from the constant by any later re-seed anyway.
     */
    public function down(): void
    {
        //
    }
};
