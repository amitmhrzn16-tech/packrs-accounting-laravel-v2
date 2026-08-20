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

    /**
     * Derive the aggregate shape from a package, so a driver that can answer at
     * package granularity only has to be fetched once.
     *
     * Returns null for an undelivered package: it carries a COD amount too, and
     * counting it would inflate the rider's expected collection.
     */
    public static function fromPackage(DmsPackageRecord $package): ?self
    {
        if (! $package->isDelivered()) {
            return null;
        }

        return new self(
            clientName: $package->vendorName,
            clientRef: $package->packageNumber,
            riderName: $package->riderName,
            riderRef: $package->riderRef,
            packages: 1,
            codAmount: $package->codAmount,
            date: $package->deliveryDate,
            branch: $package->branch,
            status: $package->status,
        );
    }
}
