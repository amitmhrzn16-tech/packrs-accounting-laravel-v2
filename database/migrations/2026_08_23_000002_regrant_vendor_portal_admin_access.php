<?php

use App\Models\Company;
use App\Models\Vendor;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Database\Migrations\Migration;

/**
 * Re-grant portal logins with admin access, less COD Cashout edit and delete.
 *
 * The previous re-seed withheld `delete` on every module. That was too broad:
 * the reasoning — a portal's records are copies, so removing one is undone on
 * the courier's next save — only holds for the records that actually are
 * copies. Applied everywhere it stopped a vendor deleting an expense they had
 * typed themselves, in their own books, as the admin of that company.
 *
 * Grants are written once, at login creation, so the logins already handed out
 * still carry the narrow set. `seedGrants` clears and rewrites the user's rows
 * for the portal, so this is idempotent.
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
        // Nothing to restore: the previous state withheld access the vendor
        // should have had.
    }
};
