<?php

namespace App\Services\Dms;

/**
 * Normalised DMS delivery row — the single shape the rest of the sync works
 * against, regardless of the DMS's raw response. One row = one client's
 * deliveries (and their COD) for a rider on a date.
 */
class DmsDeliveryRecord
{
    public function __construct(
        public readonly string $clientName,
        public readonly ?string $clientRef,
        public readonly ?string $riderName,
        public readonly ?string $riderRef,
        public readonly int $packages,
        public readonly float $codAmount,
        public readonly string $date,      // Y-m-d
        public readonly ?string $branch = null,
        public readonly ?string $status = null,
    ) {}
}
