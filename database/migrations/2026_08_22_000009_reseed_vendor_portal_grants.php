<?php

use App\Models\Company;
use App\Models\Vendor;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Database\Migrations\Migration;

/**
 * Re-grant existing portal logins under the narrowed permission set.
 *
 * Grants are written once, when a vendor is given their login. Every login
 * handed out before now carries the full `company_admin` action set — including
 * `delete`, and `edit` on COD Cashout, which are the two this change withholds.
 * Without a re-grant the new rule applies only to vendors who don't have a
 * login yet, which is nobody who has been asking.
 *
 * `seedGrants` clears and rewrites that user's rows for the portal, so this is
 * idempotent and safe to re-run.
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

    public function down(): void
    {
        // Restoring the wider set would hand back delete and cashout edit,
        // which is the thing this removed.
    }
};
