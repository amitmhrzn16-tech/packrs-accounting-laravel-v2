<?php

namespace App\Services\Dms\Sorting;

use App\Models\DeliveryArea;
use App\Models\DmsRiderAssignment;
use App\Models\RiderAreaPeriod;
use App\Models\Staff;
use App\Services\Dms\RiderCodGroup;
use Illuminate\Support\Facades\DB;

/**
 * What past deliveries say about each area.
 *
 * Reads the parcels the rider sync already stores (address, rider, day), and
 * the older ones {@see RiderLessons} has read. A parcel teaches the area its
 * rider held on that day.
 */
final class AreaHistory
{
    /** Riders move and the city grows: older parcels fade, and drop out at 75 days. */
    public const DAYS = 75;

    private const HALF_LIFE_DAYS = 30;

    /** A place typed by a person counts as this many parcels. */
    private const TYPED = 5.0;

    /** How many areas may cover for one. A fifth nearest is across the city. */
    private const NEAREST = 4;

    /** Nearer than this is a neighbour; every two areas look a little alike. */
    private const NEAR = 0.004;

    /** An area on the edge still gets this many, however thin the sign. */
    private const AT_LEAST = 2;

    /** Sure enough that a parcel belongs to another area than its rider's. */
    private const CLEARLY_ELSEWHERE = 0.9;

    /**
     * @param  array<string, array<string, float>>  $neighbours  area => other areas that can cover it, nearest first
     * @param  array<string, float>  $perDay  area => parcels on an ordinary day
     */
    private function __construct(
        public readonly AreaMatcher $matcher,
        public readonly array $neighbours,
        public readonly array $perDay,
        public readonly int $parcels,
    ) {}

    public static function forCompany(string $companyId, string $today): self
    {
        $periods = RiderAreaPeriod::where('company_id', $companyId)->get()
            ->groupBy('staff_id')
            ->map(fn ($rows) => $rows->map(fn ($p) => [
                $p->from_date?->toDateString(), $p->to_date?->toDateString(), (string) $p->area_id,
            ])->all())
            ->all();

        $deliveries = $either = [];
        foreach (self::delivered($companyId, $today, array_keys($periods)) as $row) {
            $day = $row['day'];
            $held = [];
            foreach ($periods[$row['staff_id']] as [$from, $to, $area]) {
                if (($from === null || $day >= $from) && ($to === null || $day <= $to)) {
                    $held[] = $area;
                }
            }
            if ($held === []) {
                continue;
            }
            $delivery = [
                'area' => $held[0], 'address' => $row['address'], 'day' => $day,
                'weight' => 0.5 ** ($row['age'] / self::HALF_LIFE_DAYS),
            ];
            count($held) === 1 ? $deliveries[] = $delivery : $either[] = [$delivery, $held];
        }

        $typed = self::typed($companyId);

        // The rider had more than one area: the place says which it was. One
        // that fits neither teaches nothing.
        if ($either !== []) {
            $soFar = AreaMatcher::learn([...$deliveries, ...$typed]);
            foreach ($either as [$delivery, $held]) {
                $m = $soFar->match($delivery['address'], $held);
                if ($m->sureness >= AreaMatcher::SURE) {
                    $deliveries[] = ['area' => $m->area] + $delivery;
                }
            }
        }

        return self::from($deliveries, $typed);
    }

    /**
     * @param  list<array{area: string, address: string, day: string, weight: float}>  $deliveries
     * @param  list<array{area: string, address: string, weight: float, typed: bool}>  $typed
     */
    public static function from(array $deliveries, array $typed = []): self
    {
        // A rider who covered for somebody teaches their own area the other
        // one's places. So learn twice: the second time without the parcels
        // that clearly belong elsewhere.
        $first = AreaMatcher::learn([...$deliveries, ...$typed]);
        $kept = $total = $days = [];

        foreach ($deliveries as $d) {
            $m = $first->match($d['address']);
            $elsewhere = $m->area !== null && $m->area !== $d['area'] && $m->sureness >= self::CLEARLY_ELSEWHERE;
            $area = $elsewhere ? $m->area : $d['area'];
            $total[$area] = ($total[$area] ?? 0) + 1;
            $days[$d['day']] = true;
            if (! $elsewhere) {
                $kept[] = $d;
            }
        }

        $matcher = AreaMatcher::learn([...$kept, ...$typed]);
        $span = max(1, count($days));

        return new self(
            $matcher,
            self::neighbours($matcher, $kept),
            array_map(fn ($n) => $n / $span, $total),
            count($deliveries),
        );
    }

    /**
     * Which areas can cover for which, with no map to look at.
     *
     * They share places: an address on the border could be either, so the more
     * of an area's parcels that could nearly have been the other's, the closer
     * the two are. Who has covered before is no sign of it: on a short-handed
     * day riders are sent right across the city.
     *
     * @return array<string, array<string, float>>
     */
    private static function neighbours(AreaMatcher $matcher, array $kept): array
    {
        $border = $seen = [];
        foreach ($kept as $d) {
            $m = $matcher->match($d['address']);
            if ($m->area !== $d['area']) {
                continue;
            }
            $seen[$d['area']] = ($seen[$d['area']] ?? 0) + 1;
            foreach ($m->shares as $other => $share) {
                if ((string) $other !== $d['area'] && in_array((string) $other, $m->seenIn, true)) {
                    $border[$d['area']][$other] = ($border[$d['area']][$other] ?? 0) + $share;
                }
            }
        }

        $out = [];
        $areas = array_map('strval', array_keys($seen));
        foreach ($areas as $a) {
            foreach ($areas as $b) {
                $near = $a === $b ? 0 : (($border[$a][$b] ?? 0) / $seen[$a] + ($border[$b][$a] ?? 0) / $seen[$b]) / 2;
                if ($near > 0) {
                    $out[$a][$b] = $near;
                }
            }
            if (isset($out[$a])) {
                arsort($out[$a]);
                $close = count(array_filter($out[$a], fn ($n) => $n >= self::NEAR));
                $out[$a] = array_slice($out[$a], 0, min(self::NEAREST, max(self::AT_LEAST, $close)), true);
            }
        }

        return $out;
    }

    /**
     * Where each rider really delivers, for picking their area.
     *
     * @return array<string, array{parcels: int, places: list<array{place: string, parcels: int}>}> staff id => …
     */
    public static function placesByRider(string $companyId, string $today): array
    {
        $riders = Staff::where('company_id', $companyId)->where('is_active', true)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $count = $all = $said = $parcels = [];

        foreach (self::delivered($companyId, $today, $riders) as $row) {
            $rider = $row['staff_id'];
            $parcels[$rider] = ($parcels[$rider] ?? 0) + 1;
            foreach (PlaceWords::features($row['address']) as $feature => $words) {
                if ($feature[0] !== 'w') {
                    continue;
                }
                $count[$rider][$feature] = ($count[$rider][$feature] ?? 0) + 1;
                $all[$feature] = ($all[$feature] ?? 0) + 1;
                $said[$feature][$words] = ($said[$feature][$words] ?? 0) + 1;
            }
        }

        $out = [];
        foreach ($count as $rider => $features) {
            $score = [];
            foreach ($features as $feature => $n) {
                // Often here, and mostly here.
                if ($n >= 3) {
                    $score[$feature] = $n * ($n / $all[$feature]);
                }
            }
            arsort($score);

            $places = [];
            foreach (array_keys($score) as $feature) {
                arsort($said[$feature]);
                $words = (string) array_key_first($said[$feature]);
                // "naya thimi" once, not "naya" and "thimi" after it.
                foreach ($places as $p) {
                    if (str_contains($p['place'], $words) || str_contains($words, $p['place'])) {
                        continue 2;
                    }
                }
                $places[] = ['place' => $words, 'parcels' => $features[$feature]];
                if (count($places) === 6) {
                    break;
                }
            }
            $out[$rider] = ['parcels' => $parcels[$rider], 'places' => $places];
        }

        return $out;
    }

    /**
     * How each rider's parcels fall across the areas, by the places on them alone.
     *
     * @return array<string, array<string, int>> staff id => area id => parcels, most first
     */
    public static function areasByRider(string $companyId, string $today): array
    {
        $riders = Staff::where('company_id', $companyId)->where('is_active', true)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $matcher = AreaMatcher::learn(self::typed($companyId));

        $out = [];
        foreach (self::delivered($companyId, $today, $riders) as $row) {
            $m = $matcher->match($row['address']);
            if ($m->isSure()) {
                $out[$row['staff_id']][$m->area] = ($out[$row['staff_id']][$m->area] ?? 0) + 1;
            }
        }

        return array_map(function (array $areas) {
            arsort($areas);

            return $areas;
        }, $out);
    }

    /** @return list<array{area: string, address: string, weight: float, typed: bool}> */
    private static function typed(string $companyId): array
    {
        $typed = [];
        foreach (DeliveryArea::where('company_id', $companyId)->get(['id', 'places']) as $area) {
            foreach ($area->places ?? [] as $place) {
                $typed[] = ['area' => (string) $area->id, 'address' => (string) $place, 'weight' => self::TYPED, 'typed' => true];
            }
        }

        return $typed;
    }

    /** @return \Generator<array{staff_id: string, address: string, day: string, age: int}> */
    private static function delivered(string $companyId, string $today, array $staffIds): \Generator
    {
        $since = date('Y-m-d', strtotime("{$today} -".self::DAYS.' days'));

        $rows = DmsRiderAssignment::where('company_id', $companyId)
            ->whereIn('staff_id', $staffIds)
            ->where('cod_group', RiderCodGroup::CASH)
            ->where('assigned_date', '>=', $since)
            ->whereNotNull('customer_address')
            ->toBase()
            ->select(['staff_id', 'customer_address', 'assigned_date'])
            ->orderBy('id')
            ->lazy(2000);

        // The rider sync knows better who has a parcel now.
        $lessons = DB::table('rider_lessons as l')->where('l.company_id', $companyId)
            ->whereIn('l.staff_id', $staffIds)->where('l.day', '>=', $since)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('dms_rider_assignments as a')
                ->whereColumn('a.company_id', 'l.company_id')->whereColumn('a.package_number', 'l.tracking'))
            ->select(['l.staff_id', 'l.address as customer_address', 'l.day as assigned_date'])
            ->orderBy('l.tracking')
            ->lazy(2000);

        foreach ([$rows, $lessons] as $source) {
            foreach ($source as $row) {
                $day = substr((string) $row->assigned_date, 0, 10);
                yield [
                    'staff_id' => (string) $row->staff_id,
                    'address' => (string) $row->customer_address,
                    'day' => $day,
                    'age' => max(0, (int) ((strtotime($today) - strtotime($day)) / 86400)),
                ];
            }
        }
    }
}
