<?php

namespace App\Services\Dms\Sorting;

/**
 * Who takes each parcel today, once its area is known.
 *
 * In order:
 *   1. An area with its rider in keeps its own parcels, so covering for
 *      somebody never pushes a rider's own parcels out.
 *   2. An area with nobody in is shared among the riders who are, parcel by
 *      parcel: to the area that knows that address best, less the fuller that
 *      rider already is. Areas set by hand as its cover come first.
 *   3. When every cover is full, the parcel waits a day.
 * Parcels that have already waited go first, then those marked urgent, then
 * the oldest. One that has waited a day may go over the limit: it does not
 * wait twice.
 *
 * Pure: no database, no clock.
 */
final class LoadPlanner
{
    public const HOME = 'home';

    public const COVER = 'cover';

    public const WAIT = 'wait';

    public const PERSON = 'person';

    /** Below this share of an area's places, another area is not a neighbour. */
    private const NEIGHBOUR = 0.01;

    /** A cover set by hand counts as if it knew the place this well. */
    private const BY_HAND = 1.0;

    /**
     * @param  list<array{id: string, area: ?string, sure: bool, shares: array<string, float>, waited: int, urgent: bool, booked: ?string}>  $parcels
     * @param  list<array{id: string, area: string, room: int}>  $riders  those in today, and how many parcels each can take
     * @param  array<string, array<string, float>>  $neighbours  area => other area => how often it has delivered there
     * @param  array<string, list<string>>  $chosenCovers  area => areas set by hand, first choice first
     * @return array<string, array{rider: ?string, result: string, from: ?string}> parcel id => plan
     */
    public static function plan(array $parcels, array $riders, array $neighbours, array $chosenCovers = []): array
    {
        $byArea = $load = $room = [];
        foreach ($riders as $r) {
            $byArea[$r['area']][] = $r['id'];
            $load[$r['id']] = 0;
            $room[$r['id']] = max(1, $r['room']);
        }

        usort($parcels, fn ($a, $b) => [$b['waited'] > 0, $b['urgent'], $a['booked'] ?? '9999', $a['id']]
            <=> [$a['waited'] > 0, $a['urgent'], $b['booked'] ?? '9999', $b['id']]);

        $plan = $orphans = [];
        foreach ($parcels as $p) {
            if ($p['area'] === null || ! $p['sure']) {
                $plan[$p['id']] = ['rider' => null, 'result' => self::PERSON, 'from' => null];
            } elseif (isset($byArea[$p['area']])) {
                // Two riders on one area: the one with fewer.
                $rider = self::emptiest($byArea[$p['area']], $load, $room);
                $load[$rider]++;
                $plan[$p['id']] = ['rider' => $rider, 'result' => self::HOME, 'from' => null];
            } else {
                $orphans[] = $p;
            }
        }

        foreach ($orphans as $p) {
            $best = null;
            $bestScore = 0.0;
            $hand = array_values(array_filter($chosenCovers[$p['area']] ?? [], fn ($a) => isset($byArea[$a])));

            foreach ($byArea as $area => $ids) {
                $rider = self::emptiest($ids, $load, $room);
                $full = $load[$rider] / $room[$rider];
                if ($full >= 1 && $p['waited'] === 0) {
                    continue;
                }

                $at = array_search($area, $hand, true);
                if ($at === false) {
                    // Knowing the address counts most, knowing the area next.
                    $knows = ($p['shares'][$area] ?? 0) + ($neighbours[$p['area']][$area] ?? 0);
                    if ($knows < self::NEIGHBOUR || $hand !== [] && ! self::allFull($hand, $byArea, $load, $room)) {
                        continue;
                    }
                } else {
                    $knows = self::BY_HAND / (1 + $at / 4) + ($p['shares'][$area] ?? 0);
                }

                $score = $knows * max(0.05, 1 - 0.8 * $full);
                if ($score > $bestScore) {
                    [$best, $bestScore] = [$rider, $score];
                }
            }

            if ($best !== null) {
                $load[$best]++;
            }
            $plan[$p['id']] = [
                'rider' => $best,
                'result' => $best === null ? self::WAIT : self::COVER,
                'from' => $p['area'],
            ];
        }

        return $plan;
    }

    /** @param list<string> $ids */
    private static function emptiest(array $ids, array $load, array $room): string
    {
        usort($ids, fn ($a, $b) => [$load[$a] / $room[$a], $a] <=> [$load[$b] / $room[$b], $b]);

        return $ids[0];
    }

    /** @param list<string> $areas */
    private static function allFull(array $areas, array $byArea, array $load, array $room): bool
    {
        foreach ($areas as $area) {
            foreach ($byArea[$area] as $rider) {
                if ($load[$rider] < $room[$rider]) {
                    return false;
                }
            }
        }

        return true;
    }
}
