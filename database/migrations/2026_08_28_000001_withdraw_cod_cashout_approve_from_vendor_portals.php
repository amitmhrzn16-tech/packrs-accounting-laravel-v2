<?php

use App\Models\Company;
use App\Models\Vendor;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Database\Migrations\Migration;

/**
 * Takes Approve / Reject on COD Cashout back off vendor portal logins.
 *
 * The button was never real. A portal's settlements are the courier's rows
 * copied over, and `CashoutMirror::writeMirror` carries the courier's status
 * onto the copy on every save — so a vendor's approval survived until the
 * courier's next edit and then read `pending` again, still stamped with an
 * approver. That is the same overwrite that took `edit` and `delete` away from
 * this module, and it earns `approve` the same treatment.
 *
 * What the vendor keeps: the settlement itself, and the sign-off that lasts —
 * in `pending` mode the mirror writes a money-in Transaction they approve on
 * their Transactions page, which the courier's later edits leave alone.
 *
 * Grants are written once, at login creation, so portals already handed out
 * still carry the row. `seedGrants` clears and rewrites the user's rows for the
 * portal against the current PORTAL_WITHHELD, so this is idempotent.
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
        // Nothing to restore: the action being removed authorised a control
        // that did not hold.
    }
};
