<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;

/**
 * A DMS driver that can say which rider each parcel was given to.
 *
 * Separate from {@see DmsVendorClient} because the answer comes from a
 * different report. On the admin panel, All Packages carries vendor, COD and
 * status but no rider; Deliveries carries the rider. A driver whose package
 * rows already name the rider (the JSON clients) does not need this: the
 * rider sync falls back to its package fetch and keeps the rows with a rider.
 */
interface DmsRiderAssignmentClient
{
    /**
     * Every parcel in the range that the DMS shows with a rider against it,
     * delivered or not.
     *
     * @return DmsPackageRecord[]
     */
    public function fetchRiderAssignments(DmsSyncConfig $config, string $from, string $to): array;
}
