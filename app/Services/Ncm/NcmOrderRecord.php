<?php

namespace App\Services\Ncm;

/**
 * Normalised NCM order. Everything downstream — storage, bucketing,
 * reconciliation — works against this shape, never NCM's raw JSON.
 */
class NcmOrderRecord
{
    public function __construct(
        public readonly string $orderId,
        public readonly ?string $vendorRef = null,
        public readonly ?string $customerName = null,
        public readonly ?string $customerPhone = null,
        public readonly ?string $customerAddress = null,
        public readonly ?string $pickupBranch = null,
        public readonly ?string $destinationBranch = null,
        public readonly float $codAmount = 0.0,
        public readonly float $deliveryCharge = 0.0,
        public readonly float $otherCharges = 0.0,
        public readonly ?string $status = null,
        public readonly ?string $orderDate = null,
        public readonly ?string $deliveredAt = null,
        public readonly ?string $releasedAt = null,
        /** Untouched source row, kept for auditing and re-mapping. */
        public readonly array $raw = [],
    ) {}

    /**
     * What the vendor should actually receive: COD collected from the customer
     * less NCM's delivery and ancillary charges. Never negative — a charge that
     * exceeds the COD is a data problem, not a debt owed to NCM.
     */
    public function payableAmount(): float
    {
        return max(0.0, round($this->codAmount - $this->deliveryCharge - $this->otherCharges, 2));
    }
}
