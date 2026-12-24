<?php

namespace App\Services\Dms\LabelEntry;

/**
 * How one client's parcels go.
 *
 * Most clients have two ways: inside the valley with Packrs, outside with NCM.
 * That is what a client starts with. One that sends some another way says so
 * here, and those parcels are left to a person.
 */
final class ClientRule
{
    public function __construct(
        // The client in the DMS, or null while nobody has chosen it.
        public readonly ?string $vendorId = null,
        public readonly bool $insideByPackrs = true,
        public readonly bool $outsideByNcm = true,
        // home, branch or normal_branch, for a label that doesn't say.
        public readonly ?string $outsideDelivery = null,
        // What "+ charge" on a label adds to the amount.
        public readonly ?int $charge = null,
        // Everything from this group is left to a person.
        public readonly bool $byHand = false,
    ) {}
}
