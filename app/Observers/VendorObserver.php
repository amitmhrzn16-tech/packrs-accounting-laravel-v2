<?php

namespace App\Observers;

use App\Models\Vendor;
use App\Services\MarketingClientSync;

/**
 * Mirrors vendor creates/edits to the marketing CRM's client list.
 *
 * Scope: only the company wired up for the marketing integration
 * (MARKETING_API_DEFAULT_COMPANY_ID) syncs out — other tenants' vendors stay
 * local. Inbound upserts from marketing run under Vendor::withoutEvents, so
 * this observer never fires for them (the loop guard).
 *
 * The push is best-effort: MarketingClientSync no-ops when unconfigured and
 * swallows transport errors, so a vendor save never fails because of it.
 */
class VendorObserver
{
    public function __construct(private readonly MarketingClientSync $sync)
    {
    }

    public function created(Vendor $vendor): void
    {
        $this->maybePush($vendor);
    }

    public function updated(Vendor $vendor): void
    {
        $this->maybePush($vendor);
    }

    private function maybePush(Vendor $vendor): void
    {
        $defaultCompanyId = config('app.marketing_api_default_company_id');
        if ($defaultCompanyId && $vendor->company_id === $defaultCompanyId) {
            $this->sync->push($vendor);
        }
    }
}
