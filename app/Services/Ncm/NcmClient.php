<?php

namespace App\Services\Ncm;

use App\Models\NcmConfig;

/**
 * Contract for talking to the Nepal Can Move vendor API. HttpNcmClient calls
 * the real service; tests bind a fake. Read-only by design — nothing here
 * creates or mutates anything inside NCM.
 */
interface NcmClient
{
    /**
     * Fetch the vendor's orders for a date range (inclusive, Y-m-d).
     *
     * @return NcmOrderRecord[]
     */
    public function fetchOrders(NcmConfig $config, string $from, string $to): array;

    /**
     * Cheap authenticated round trip used by the "Test connection" button.
     *
     * @return array{ok: bool, status: int|null, message: string, sample: mixed}
     */
    public function testConnection(NcmConfig $config): array;
}
