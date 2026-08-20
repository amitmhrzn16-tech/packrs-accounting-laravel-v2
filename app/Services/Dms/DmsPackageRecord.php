<?php

namespace App\Services\Dms;

/**
 * Normalised DMS package row — one physical package, with its vendor, customer
 * and COD detail.
 *
 * This is the finer-grained sibling of {@see DmsDeliveryRecord}, which collapses
 * a day into one row per vendor+rider. Everything downstream works against this
 * shape, so no part of the sync depends on the DMS's raw JSON or, in the
 * scraping driver's case, its table layout.
 *
 * `raw` carries the untouched source row so a field nobody anticipated is still
 * recoverable from the database without re-fetching it from the DMS.
 */
class DmsPackageRecord
{
    public function __construct(
        public readonly string $packageNumber,
        public readonly string $vendorName,
        public readonly ?string $vendorRef = null,
        /**
         * The vendor's own order number, as carried on the parcel. This is the
         * only thing that lets a shop join a settlement line back to the order
         * that raised it, so it is worth chasing even when the DMS is vague
         * about which field holds it.
         */
        public readonly ?string $orderRef = null,
        public readonly ?string $customerName = null,
        public readonly ?string $customerPhone = null,
        public readonly ?string $customerAddress = null,
        public readonly ?string $branch = null,
        public readonly ?string $packageType = null,
        public readonly ?string $status = null,
        public readonly float $codAmount = 0.0,
        public readonly ?float $deliveryCharge = null,
        public readonly ?string $riderName = null,
        public readonly ?string $riderRef = null,
        public readonly ?string $createdDate = null,   // Y-m-d
        public readonly ?string $deliveryDate = null,  // Y-m-d, null until delivered
        public readonly array $raw = [],
    ) {}

    /**
     * Whether this package's COD has actually been collected.
     *
     * A delivery date is the structural signal — an undelivered package carries
     * a COD amount too, and counting those would inflate both the rider's
     * expected collection and the vendor's payable.
     */
    public function isDelivered(): bool
    {
        return $this->deliveryDate !== null;
    }

    /** The date this package belongs to for reconciliation purposes. */
    public function effectiveDate(): ?string
    {
        return $this->deliveryDate ?? $this->createdDate;
    }
}
