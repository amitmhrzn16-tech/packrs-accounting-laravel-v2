<?php

use App\Models\Company;
use App\Models\Vendor;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Database\Migrations\Migration;

/**
 * Bring portals created before the courier-only list grew into line.
 *
 * Provisioning switches off the modules that belong to the courier's own
 * operation and names the vendor list "Suppliers". Both are applied when a
 * portal is created, so the portals that already existed kept an HR area
 * describing the courier's riders and a "Vendors / Clients" page whose title
 * means the opposite thing on their side of the relationship.
 *
 * That left the fix invisible to anyone with existing portals — the code
 * shipped and nothing they could see had changed. `vendors:backfill-portals
 * --tidy-modules` does this on demand, but it needs shell access to the server;
 * a migration reaches production on the next deploy.
 *
 * Deliberately once, via a migration, rather than on every deploy: a portal
 * that genuinely wants HR for its own staff switches it back on in Settings →
 * Modules, and a repeating job would keep undoing that choice. For the same
 * reason a label its operator has renamed is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $portals = Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->pluck('portal_company_id')
            ->unique();

        $service = app(VendorPortalService::class);

        foreach ($portals as $companyId) {
            if ($company = Company::find($companyId)) {
                $service->tidyPortalForVendorUse($company);
            }
        }
    }

    public function down(): void
    {
        // Deliberately irreversible. Re-enabling these would hand every vendor
        // portal back an HR area for somebody else's workforce, and there is no
        // record of which ones had it switched on by choice beforehand.
    }
};
