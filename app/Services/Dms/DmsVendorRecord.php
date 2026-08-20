<?php

namespace App\Services\Dms;

/**
 * A vendor (merchant) as the DMS lists it. Used to discover and refresh
 * `dms_vendor_accounts` rather than making an operator type each vendor in by
 * hand, and to resolve the vendor ids the master_per_vendor auth mode has to
 * loop over.
 */
class DmsVendorRecord
{
    public function __construct(
        public readonly string $ref,
        public readonly string $name,
        public readonly ?string $phone = null,
        public readonly ?string $email = null,
        public readonly ?string $address = null,
        public readonly bool $isActive = true,
        public readonly array $raw = [],
    ) {}
}
