<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;

/**
 * Contract for talking to the external DMS. The concrete HttpDmsClient calls
 * the real API; tests bind a fake. Everything downstream (reconciliation,
 * deduction, statements) works against the normalised DmsDeliveryRecord shape
 * this returns, so it never depends on the DMS's raw JSON.
 */
interface DmsClient
{
    /**
     * Fetch every client's delivery/COD rows for a date using the company's
     * master DMS credential.
     *
     * @return DmsDeliveryRecord[]
     */
    public function fetchDeliveries(DmsSyncConfig $config, string $date): array;
}
