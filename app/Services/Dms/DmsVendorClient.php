<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;

/**
 * A DMS driver that can also answer at vendor and package granularity.
 *
 * Kept separate from {@see DmsClient} rather than folded into it because the
 * two answer different questions, and not every driver can answer both. The
 * sync degrades cleanly: a driver that only implements DmsClient still produces
 * the aggregate rider reconciliation, and the package tables simply stay empty.
 */
interface DmsVendorClient extends DmsClient
{
    /**
     * Every package the credential can see in the date range, inclusive.
     *
     * When $vendor is given the fetch is scoped to that vendor — required by
     * the vendor_key and master_per_vendor auth modes, ignored by master, which
     * returns every vendor's packages in one response.
     *
     * @return DmsPackageRecord[]
     */
    public function fetchPackages(
        DmsSyncConfig $config,
        string $from,
        string $to,
        ?DmsVendorAccount $vendor = null,
    ): array;

    /**
     * The vendors the DMS knows about, for discovery and for the per-vendor
     * fetch loop.
     *
     * @return DmsVendorRecord[]
     */
    public function fetchVendors(DmsSyncConfig $config): array;
}
