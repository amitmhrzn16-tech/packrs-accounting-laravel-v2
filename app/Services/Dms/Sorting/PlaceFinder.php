<?php

namespace App\Services\Dms\Sorting;

/**
 * The one place an address names, out of the places we know.
 *
 * For counting: a year of parcels by place, which add up to areas however the
 * areas are drawn later. Pure, like the matcher.
 */
final class PlaceFinder
{
    /** @var array<string, string> feature => place */
    private array $places = [];

    /** @var array<string, string> */
    private array $cities = [];

    /**
     * @param  iterable<string>  $places
     * @param  iterable<string>  $cities  said only when the address has nothing nearer
     */
    public function __construct(iterable $places, iterable $cities = [])
    {
        foreach ($cities as $city) {
            $this->cities['w:'.self::key($city)] = $city;
        }

        $bones = [];
        foreach ($places as $place) {
            if (self::key($place) === '') {
                continue;
            }
            $this->places['w:'.self::key($place)] ??= $place;
            foreach (array_keys(PlaceWords::features($place)) as $feature) {
                // The whole name's skeleton, and long enough to mean one place.
                if ($feature[0] === 's' && strlen($feature) >= 6 && $feature === 's:'.PlaceWords::skeleton(self::key($place))) {
                    $bones[$feature][$place] = true;
                }
            }
        }
        foreach ($bones as $feature => $names) {
            if (count($names) === 1) {
                $this->places[$feature] = array_key_first($names);
            }
        }
    }

    public static function forAreas(iterable $areas): self
    {
        $places = config('delivery_areas.between');
        foreach (config('delivery_areas.areas') as $area) {
            array_push($places, ...$area['places']);
        }
        foreach ($areas as $area) {
            array_push($places, ...($area->places ?? []));
        }

        return new self($places, config('delivery_areas.only_the_city'));
    }

    /** One place, however it is typed: "Naya Thimi" and "nayathimi" have one key. */
    public static function key(string $place): string
    {
        return PlaceWords::fold(implode('', PlaceWords::words($place)));
    }

    public function find(string $address): ?string
    {
        $found = $rank = null;
        foreach (PlaceWords::features($address) as $feature => $said) {
            $place = $this->places[$feature] ?? null;
            if ($place === null || isset($this->cities[$feature])) {
                continue;
            }
            // Two words name a place better than one, and a word better than its
            // bones. Of two as good, the first one written.
            $own = ($feature[0] === 'w' ? 2 : 0) + (str_contains($said, ' ') ? 1 : 0);
            if ($rank === null || $own > $rank) {
                [$found, $rank] = [$place, $own];
            }
        }
        if ($found !== null) {
            return $found;
        }

        foreach (array_keys(PlaceWords::features($address)) as $feature) {
            if (isset($this->cities[$feature])) {
                return $this->cities[$feature];
            }
        }

        return null;
    }
}
