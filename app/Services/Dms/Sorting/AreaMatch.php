<?php

namespace App\Services\Dms\Sorting;

/** Where an address was placed, how sure that is, and what it rests on. */
final class AreaMatch
{
    /**
     * @param  array<string, float>  $shares  area => share, best first
     * @param  list<string>  $seenIn  areas that have had a parcel to one of these places
     */
    public function __construct(
        public readonly ?string $area,
        public readonly float $sureness,
        public readonly array $shares,
        public readonly ?string $place,
        public readonly int $here,
        public readonly int $of,
        public readonly array $seenIn = [],
    ) {}

    public function isSure(): bool
    {
        return $this->area !== null && $this->sureness >= AreaMatcher::SURE;
    }

    /** "suryabinayak: 118 of 124 recent parcels went to this area" */
    public function reason(): string
    {
        if ($this->place === null) {
            return 'No place in this address has been delivered to before.';
        }

        if ($this->here === 0) {
            return "{$this->place} is on this area's list of places";
        }

        return "{$this->place}: {$this->here} of {$this->of} recent parcels went to this area";
    }
}
