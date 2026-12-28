<?php

namespace App\Services\Dms\LabelEntry;

use App\Services\Dms\Sorting\PlaceWords;

/**
 * Inside the valley or outside it, and to which town, from an address.
 *
 * It answers only when the words leave one reading. A valley place and a town
 * in one address, two towns, a district with no town, or no place we know, is
 * for a person: a parcel sent to the wrong end of the country costs a week.
 *
 * Pure: the lists come in, nothing is looked up.
 */
final class PlaceRule
{
    /** @var array<string, true> feature => a place in the valley */
    private array $valley = [];

    /** @var array<string, true> the same, but found in other towns as well */
    private array $everywhere = [];

    /** @var array<string, array<string, true>> feature => ids of towns */
    private array $towns = [];

    /** @var array<string, true> */
    private array $districts = [];

    /** @var array<string, true> towns the form doesn't have */
    private array $elsewhere = [];

    /** @var array<string, string> id => name */
    private array $names = [];

    /**
     * @param  iterable<string>  $valley
     * @param  array<int|string, string>  $towns  id => name, from the DMS form
     * @param  iterable<string>  $districts
     * @param  array<string, string>  $alsoCalled  another name => the form's name
     * @param  iterable<string>  $everywhere
     * @param  iterable<string>  $notOnTheForm  towns that have no id
     */
    public function __construct(iterable $valley, array $towns, iterable $districts, array $alsoCalled = [],
        iterable $everywhere = [], iterable $notOnTheForm = [])
    {
        foreach ($everywhere as $place) {
            $this->everywhere[self::key($place)] = true;
        }
        foreach ($valley as $place) {
            $this->valley[self::key($place)] = true;
        }
        foreach ($districts as $district) {
            $this->districts[self::key($district)] = true;
        }

        $byName = $short = [];
        foreach ($towns as $id => $name) {
            $id = (string) $id;
            $this->names[$id] = $name;
            $byName[self::key($name)] = $id;
            $this->addTown(self::key($name), $id);
            // "BAGLUNG BAZAR" is written "Baglung". Only where that is not a
            // district too, which would say less than a town.
            $bare = self::key((string) preg_replace('/\s+(bazar|bazaar|khalanga)$/i', '', $name));
            $short[$bare][$id] = true;
        }
        foreach ($short as $key => $ids) {
            if (count($ids) === 1 && ! isset($this->districts[$key])) {
                $this->addTown($key, (string) array_key_first($ids));
            }
        }
        foreach ($notOnTheForm as $town) {
            if (! isset($this->towns[self::key($town)])) {
                $this->elsewhere[self::key($town)] = true;
            }
        }
        foreach ($alsoCalled as $other => $name) {
            if (isset($byName[self::key($name)])) {
                $this->addTown(self::key($other), $byName[self::key($name)]);
            }
        }
    }

    /** With the lists this app keeps, and the form's own towns. */
    public static function forTowns(array $towns): self
    {
        $valley = [...config('delivery_areas.between'), ...config('delivery_areas.only_the_city')];
        foreach (config('delivery_areas.areas') as $area) {
            array_push($valley, ...$area['places']);
        }

        return new self($valley, $towns, config('label_places.districts'),
            config('label_places.also_called'), config('label_places.found_everywhere'), config('label_places.not_on_the_form'));
    }

    public function decide(string $address): PlaceAnswer
    {
        $valley = $everywhere = $towns = $district = $elsewhere = [];

        foreach (self::parts($address) as $key => $said) {
            // Asked first: a valley place that is on the towns' list as well,
            // like Kalanki, is the one in the valley.
            if (isset($this->valley[$key])) {
                isset($this->everywhere[$key]) ? $everywhere[$said] = true : $valley[$said] = true;
            } elseif (isset($this->towns[$key])) {
                $towns[$said] = $this->towns[$key];
            } elseif (isset($this->elsewhere[$key])) {
                $elsewhere[] = $said;
            } elseif (isset($this->districts[$key])) {
                $district[$said] = true;
            }
        }

        // "Patan Baitadi" is one town, and the "Patan" in it is not another place.
        foreach (array_keys($towns) as $said) {
            if (! str_contains($said, ' ')) {
                continue;
            }
            foreach (explode(' ', $said) as $word) {
                unset($valley[$word], $everywhere[$word], $towns[$word], $district[$word]);
            }
        }

        // Siraha is a town and a district. In "Lahan, Siraha" it is the district.
        if (count($towns) > 1) {
            $towns = array_filter($towns, fn (string $said) => ! isset($this->districts[self::key($said)]), ARRAY_FILTER_USE_KEY) ?: $towns;
        }

        $ids = [];
        foreach ($towns as $found) {
            $ids += $found;
        }

        if ($elsewhere !== []) {
            return $this->unsure('The DMS form has no town called '.ucfirst($elsewhere[0]).'.');
        }
        if ($valley !== []) {
            return $ids === [] && $district === []
                ? new PlaceAnswer(PlaceAnswer::INSIDE)
                : $this->unsure('The address names a place in the valley and one outside it.');
        }
        if (count($ids) === 1) {
            $id = (string) array_key_first($ids);

            return new PlaceAnswer(PlaceAnswer::OUTSIDE, '', $id, $this->names[$id]);
        }
        if (count($ids) > 1) {
            return $this->unsure('The address names more than one town.');
        }
        if ($district !== []) {
            return $this->unsure('Outside the valley, but the address doesn\'t say which town.');
        }

        return $everywhere !== []
            ? $this->unsure('That place is found in several towns.')
            : $this->unsure('No place we know is in the address.');
    }

    /** The place an address names, for a person to recognise it by. Empty when we know none. */
    public function named(string $address): string
    {
        foreach (self::parts($address) as $key => $said) {
            if (isset($this->valley[$key]) || isset($this->towns[$key]) || isset($this->districts[$key])) {
                return ucwords($said);
            }
        }

        return '';
    }

    private function unsure(string $why): PlaceAnswer
    {
        return new PlaceAnswer(PlaceAnswer::UNSURE, $why);
    }

    private function addTown(string $key, string $id): void
    {
        if ($key !== '') {
            $this->towns[$key][$id] = true;
        }
    }

    /** One spelling for a name of one, two or three words. */
    private static function key(string $name): string
    {
        return PlaceWords::fold(implode('', self::words($name)));
    }

    /** @return array<string, string> key => the words it was read from, longest first */
    private static function parts(string $address): array
    {
        $words = self::words($address);
        $parts = [];
        foreach ([3, 2, 1] as $length) {
            for ($i = 0; $i + $length <= count($words); $i++) {
                $said = array_slice($words, $i, $length);
                $parts[PlaceWords::fold(implode('', $said))] ??= implode(' ', $said);
            }
        }

        return $parts;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $plain = preg_replace('/[^a-z]+/', ' ', mb_strtolower($text)) ?? '';

        return array_values(array_filter(explode(' ', $plain), fn (string $w) => strlen($w) >= 2));
    }
}
