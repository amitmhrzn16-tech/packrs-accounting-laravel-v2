<?php

namespace App\Services\Dms\LabelEntry;

/** Whether a label may be entered, and as what. */
final class Verdict
{
    /** The DMS form's own keys for how a parcel goes outside the valley. */
    public const DELIVERY = [
        'home' => 'express_home_delivery_rate',
        'branch' => 'express_rate',
        'normal_branch' => 'courier_rate',
    ];

    private function __construct(
        public readonly bool $ready,
        public readonly string $why,
        public readonly ?string $side = null,
        public readonly ?string $townId = null,
        public readonly ?string $town = null,
        public readonly ?string $deliveryType = null,
        public readonly ?int $amount = null,
    ) {}

    public static function staff(string $why): self
    {
        return new self(false, $why);
    }

    public static function enter(PlaceAnswer $place, ?string $delivery, int $amount): self
    {
        return new self(true, '', $place->side, $place->townId, $place->town,
            $delivery === null ? null : self::DELIVERY[$delivery], $amount);
    }
}
