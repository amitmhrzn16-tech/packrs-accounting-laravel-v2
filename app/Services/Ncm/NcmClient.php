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
     * NOTE: NCM publishes no bulk order-list endpoint — /api/v1/order takes a
     * single ?id=. This stays on the interface for a DMS-style deployment that
     * does expose a list, but against NCM proper it will fail; fetchOrder() is
     * the read that actually works there.
     *
     * @return NcmOrderRecord[]
     */
    public function fetchOrders(NcmConfig $config, string $from, string $to): array;

    /**
     * Fetch a single order by NCM's id. Null when NCM doesn't know it.
     *
     * This is the read NCM actually offers, and backs both webhook enrichment
     * and refreshing orders already held.
     */
    public function fetchOrder(NcmConfig $config, string $orderId): ?NcmOrderRecord;

    /**
     * Cheap authenticated round trip used by the "Test connection" button.
     *
     * @return array{ok: bool, status: int|null, message: string, sample: mixed}
     */
    public function testConnection(NcmConfig $config): array;
}
