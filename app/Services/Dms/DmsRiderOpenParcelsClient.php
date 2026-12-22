<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;

/**
 * A DMS driver that can list the COD parcels each rider holds right now as
 * Ready to Deliver, Postponed, Call Not Received or Location Change.
 *
 * Separate from {@see DmsRiderAssignmentClient} because these are read as they
 * stand, not by day: a postponed parcel stays on the rider's list until
 * somebody changes its status, then leaves it.
 */
interface DmsRiderOpenParcelsClient
{
    /** @return DmsPackageRecord[] each with its rider named */
    public function fetchRiderOpenParcels(DmsSyncConfig $config): array;
}
