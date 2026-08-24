<?php

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Vendor;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Database\Migrations\Migration;

/**
 * Give existing portal logins the company role their access already assumed.
 *
 * `grantAccess` writes `company_admin` on the CompanyUser row, but only when
 * credentials are issued or re-issued. A login handed out before that line
 * shipped kept whatever role it was created with, and the earlier re-grant
 * migration rewrote the module grants without touching the role.
 *
 * That split matters because approval does not read the grants. It reads the
 * role — `User::canApprove($companyId)` — so a vendor could open an entry, see
 * every action available to them, press Verify, and be told only admins and
 * accountants may approve the books they are the admin of. Bulk verify fails
 * the same way, and louder: one refusal for the whole batch.
 *
 * The role is the vendor's own portal, never the courier's books: the company
 * being promoted here is the one provisioned for that vendor, and the only
 * member of it is the login the courier issued them.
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

                if (! $portal || ! $user) {
                    return;
                }

                CompanyUser::withoutGlobalScopes()->updateOrCreate(
                    ['company_id' => $portal->id, 'user_id' => $user->id],
                    ['role' => 'company_admin'],
                );

                // The grants are rewritten from the role, so keeping them in
                // step here means a portal fixed by this migration needs no
                // second pass.
                $service->seedGrants($portal, $user, 'company_admin');
            });
    }

    public function down(): void
    {
        // Deliberately irreversible: there is no record of which role each
        // login held beforehand, and every one of them was too narrow.
    }
};
