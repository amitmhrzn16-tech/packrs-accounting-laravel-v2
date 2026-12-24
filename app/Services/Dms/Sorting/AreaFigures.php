<?php

namespace App\Services\Dms\Sorting;

use App\Models\DeliveryArea;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A year of parcels, area by area, for the Delivery Areas page.
 *
 * The counts are kept by place and added up to areas here, so a place moved to
 * another area moves its whole year with it.
 */
final class AreaFigures
{
    /** Long enough that one festival week does not look like growth. */
    private const RECENT = 90;

    /** @return array<string, mixed> */
    public static function forCompany(string $companyId, string $today): array
    {
        $areas = DeliveryArea::with('riders:staff.id,staff.name,staff.is_active')
            ->where('company_id', $companyId)->orderBy('name')->get();

        $day = fn (int $back) => CarbonImmutable::parse($today)->subDays($back)->toDateString();
        [$from, $recent, $before] = [$day(PlaceCounter::DAYS), $day(self::RECENT), $day(2 * self::RECENT)];

        $read = DB::table('delivery_place_days')->where('company_id', $companyId)->where('day', '>=', $from)->where('place', '')
            ->selectRaw('count(*) as days, min(day) as first_day, max(day) as last_day')
            ->selectRaw('sum(case when day >= ? then 1 else 0 end) as recent', [$recent])
            ->selectRaw('sum(case when day >= ? and day < ? then 1 else 0 end) as earlier', [$before, $recent])
            ->first();
        $places = DB::table('delivery_place_days')->where('company_id', $companyId)->where('day', '>=', $from)
            ->groupBy('place')->select('place')
            ->selectRaw('sum(parcels) as parcels, sum(amount) as amount')
            ->selectRaw('sum(case when day >= ? then parcels else 0 end) as recent', [$recent])
            ->selectRaw('sum(case when day >= ? and day < ? then parcels else 0 end) as earlier', [$before, $recent])
            ->orderByDesc('parcels')->get();

        $areaOf = [];
        foreach ($areas as $area) {
            foreach ($area->places ?? [] as $place) {
                $areaOf[PlaceFinder::key($place)] ??= (string) $area->id;
            }
        }
        $cities = array_flip(config('delivery_areas.only_the_city'));

        $sum = $counted = $loose = [];
        $vague = $unknown = $all = 0;
        foreach ($places as $p) {
            $n = (int) $p->parcels;
            $all += $n;
            $id = $areaOf[PlaceFinder::key($p->place)] ?? null;
            if ($p->place === '') {
                $unknown = $n;
            } elseif ($id !== null) {
                $counted[$id][PlaceFinder::key($p->place)] = $n;
                foreach (['parcels', 'amount', 'recent', 'earlier'] as $what) {
                    $sum[$id][$what] = ($sum[$id][$what] ?? 0) + (float) $p->$what;
                }
            } elseif (isset($cities[$p->place])) {
                $vague += $n;
            } else {
                $loose[] = ['place' => Str::title($p->place), 'parcels' => $n];
            }
        }

        $perDay = fn (float $n, int $days): ?float => $days > 0 ? $n / $days : null;
        $rows = $areas->map(function (DeliveryArea $a) use ($sum, $counted, $read, $all, $perDay) {
            $s = $sum[$a->id] ?? ['parcels' => 0, 'amount' => 0, 'recent' => 0, 'earlier' => 0];
            $now = $perDay($s['recent'], (int) $read->recent);
            $then = $perDay($s['earlier'], (int) $read->earlier);
            $listed = array_map(fn ($p) => ['place' => Str::title($p), 'parcels' => $counted[$a->id][PlaceFinder::key($p)] ?? 0], $a->places ?? []);
            usort($listed, fn ($x, $y) => [$y['parcels'], $x['place']] <=> [$x['parcels'], $y['place']]);

            return [
                'id' => (string) $a->id, 'name' => $a->name,
                'riders' => $a->riders->where('is_active', true)->sortBy('name')
                    ->map(fn ($r) => ['id' => (string) $r->id, 'name' => $r->name])->values(),
                'places' => $listed,
                'parcels' => (int) $s['parcels'],
                'share' => $all > 0 ? round($s['parcels'] / $all, 4) : null,
                'per_day' => $now === null ? null : round($now, 1),
                'change' => $now !== null && $then > 0 ? round($now / $then - 1, 3) : null,
                'average_amount' => $s['parcels'] > 0 ? round($s['amount'] / $s['parcels']) : null,
            ];
        })->sortByDesc('parcels')->values();

        return [
            'days' => (int) $read->days, 'of_days' => PlaceCounter::DAYS,
            'from' => $read->first_day === null ? null : substr((string) $read->first_day, 0, 10),
            'to' => $read->last_day === null ? null : substr((string) $read->last_day, 0, 10),
            'parcels' => $all, 'areas' => $rows,
            // Named in addresses and in nobody's area.
            'loose' => $loose, 'only_the_city' => $vague, 'unknown' => $unknown,
        ];
    }
}
