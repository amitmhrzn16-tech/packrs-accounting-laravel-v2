<?php

namespace App\Services\Dms\LabelEntry;

/** One parcel, ready for the DMS form. */
final class NewParcel
{
    public function __construct(
        public readonly string $vendorId,
        public readonly string $branchId,
        public readonly string $name,
        public readonly string $phone,
        public readonly ?string $secondPhone,
        public readonly string $address,
        public readonly int $amount,
        public readonly string $remarks = '',
        // These three only for a parcel going outside the valley.
        public readonly ?string $fromId = null,
        public readonly ?string $townId = null,
        public readonly ?string $deliveryType = null,
    ) {}
}
