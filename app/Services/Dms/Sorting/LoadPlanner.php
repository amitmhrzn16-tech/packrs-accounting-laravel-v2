<?php

namespace App\Services\Dms\Sorting;

/**
 * Who takes each parcel today, once its area is known.
 *
 * In order:
 *   1. An area with its rider in keeps its own parcels, so covering for
 *      somebody never pushes a rider's own parcels out.
 *   2. A relief rider, who has no area of their own, takes over a whole area
 *      with nobody in: the one with the most parcels.
 *   3. What is left is shared among the riders of nearby areas, parcel by
 *      parcel: to the area that knows that address best, less the fuller that
 *      rider already is. Areas set by hand as its cover come first.
 *   4. When every cover is full, the parcel waits a day.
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

    /** An address this likely to be another area's can go there, neighbour or not. */
    private const ON_THE_BORDER = 0.05;

    /** A cover set by hand counts as if it knew the place this well. */
    private const BY_HAND = 1.0;

    /**
     * @param  list<array{id: string, area: ?string, sure: bool, shares: array<string, float>, waited: int, urgent: bool, booked: ?string}>  $parcels
     * @param  list<array{id: string, areas: list<string>, room: int}>  $riders  those in today, and how many parcels each can take. A relief rider has no areas
     * @param  array<string, array<string, float>>  $neighbours  area => the areas near it => how near
     * @param  array<string, list<string>>  $chosenCovers  area => areas set by hand, first choice first
     * @return array<string, array{rider: ?string, result: string, from: ?string}> parcel id => plan
     */
    public static function plan(array $parcels, array $riders, array $neighbours, array $chosenCovers = []): array
    {
        $byArea = $load = $room = $relief = [];
        foreach ($riders as $r) {
            if ($r['areas'] === []) {
                $relief[] = $r['id'];
            }
            foreach ($r['areas'] as $area) {
                $byArea[$area][] = $r['id'];
            }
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

        $size = array_count_values(array_column($orphans, 'area'));
        arsort($size);
        // One relief rider to an area, the biggest first. Never two halves of
        // the city for one person while neighbours can take the other.
        $sent = array_combine(
            array_slice(array_map('strval', array_keys($size)), 0, count($relief)),
            array_slice($relief, 0, count($size)),
        );

        foreach ($orphans as $p) {
            $reliever = $sent[$p['area']] ?? null;
            if ($reliever !== null && ($load[$reliever] < $room[$reliever] || $p['waited'] > 0)) {
                $load[$reliever]++;
                $plan[$p['id']] = ['rider' => $reliever, 'result' => self::COVER, 'from' => $p['area']];

                continue;
            }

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
                    $near = $neighbours[$p['area']][$area] ?? 0;
                    $known = $p['shares'][$area] ?? 0;
                    // The address picks among the neighbours; it stands alone
                    // only for an area with none.
                    $borders = ($neighbours[$p['area']] ?? []) === [] ? $known >= self::ON_THE_BORDER : $near > 0;
                    if (! $borders
                        || ($hand !== [] && ! self::allFull($hand, $byArea, $load, $room))) {
                        continue;
                    }
                    $knows = $known + $near;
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
