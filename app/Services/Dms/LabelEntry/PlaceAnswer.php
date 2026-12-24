<?php

namespace App\Services\Dms\LabelEntry;

/** Where a label's address lies, as far as its words say. */
final class PlaceAnswer
{
    public const INSIDE = 'inside';

    public const OUTSIDE = 'outside';

    public const UNSURE = 'unsure';

    public function __construct(
        public readonly string $side,
        public readonly string $why = '',
        // The town on the DMS form's list, for a parcel going outside.
        public readonly ?string $townId = null,
        public readonly ?string $town = null,
    ) {}
}
