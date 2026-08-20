<?php

namespace App\Observers;

use App\Models\DmsPackage;
use App\Services\Vendors\VendorShopWebhookNotifier;

/**
 * Announces a parcel's progress to the vendor's own shop.
 *
 * On `saved` rather than on the sync service, because packages are also written
 * by backfills and by hand, and a shop that only heard about the scheduled runs
 * would have gaps it could never explain.
 *
 * The gate matters: a DMS sync re-reads whole pages and re-saves rows that did
 * not move. Without the `wasChanged` check every run would re-walk thousands of
 * unchanged parcels through the notifier — which would dedupe them, but only
 * after a query each.
 */
class DmsPackageWebhookObserver
{
    public function saved(DmsPackage $package): void
    {
        $moved = $package->wasRecentlyCreated
            || $package->wasChanged('status')
            || $package->wasChanged('delivery_date');

        if (! $moved) {
            return;
        }

        app(VendorShopWebhookNotifier::class)->packageChanged($package);
    }
}
