<?php

namespace App\Services\Dms\Forecast;

use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\LabelPhoto;
use App\Models\RiderLocationPing;
use App\Models\Staff;
use App\Services\Dms\Sorting\PlaceFinder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How a day of deliveries runs: when parcels arrive, when they are given to
 * riders, when they reach the door, and where riders are at each hour.
 */
final class DispatchHours
{
    /** Days of sampled parcels added up. */
    private const DAYS = 45;

    /** Days of rider locations added up. They are many points, so fewer. */
    private const LOCATION_DAYS = 7;

    /** Squares of about a kilometre. */
    private const SQUARE = 2;

    /** A fix further out than this could be the next square. */
    private const MAX_ACCURACY_M = 200;

    /** @return array<string, mixed> */
    public static function forCompany(Company $company, bool $nameRiders = false): array
    {
        $today = CarbonImmutable::parse($company->now()->toDateString());
        $rows = DB::table('dispatch_hour_counts')->where('company_id', $company->id)
            ->where('day', '>=', $today->subDays(self::DAYS)->toDateString())
            ->groupBy('step', 'hour', 'place')->selectRaw('step, hour, place, sum(parcels) as parcels, count(distinct day) as days')->get();

        $areaOf = [];
        foreach (DeliveryArea::where('company_id', $company->id)->get(['name', 'places']) as $area) {
            foreach ($area->places ?? [] as $place) {
                $areaOf[PlaceFinder::key($place)] ??= $area->name;
            }
        }

        $steps = array_fill_keys(array_values(ForecastReader::STEPS), array_fill(0, 24, 0));
        $areas = [];
        $sampled = $days = 0;
        foreach ($rows as $r) {
            $n = (int) $r->parcels;
            if ($r->step === '') {
                [$sampled, $days] = [$n, (int) $r->days];

                continue;
            }
            $steps[$r->step][(int) $r->hour] += $n;
            $area = $r->step === 'delivered' && $r->place !== '' ? ($areaOf[PlaceFinder::key($r->place)] ?? null) : null;
            if ($area !== null) {
                $areas[$area][(int) $r->hour] = ($areas[$area][(int) $r->hour] ?? 0) + $n;
            }
        }

        return [
            'parcels' => $sampled, 'days' => $days, 'steps' => $steps,
            'areas' => self::busiestHours($areas),
            'locations' => self::locations($company, $today, $nameRiders),
            'photos' => self::photos($company, $today),
        ];
    }

    /**
     * The two hours each step is busiest in, with the share of the parcels in them.
     *
     * @return array<string, array{from: string, to: string, share: float}>|null null before any were read
     */
    public static function busiest(Company $company): ?array
    {
        $rows = DB::table('dispatch_hour_counts')->where('company_id', $company->id)->where('step', '!=', '')
            ->where('day', '>=', $company->now()->subDays(self::DAYS)->toDateString())
            ->groupBy('step', 'hour')->selectRaw('step, hour, sum(parcels) as parcels')->get();
        $steps = [];
        foreach ($rows as $r) {
            $steps[$r->step][(int) $r->hour] = (int) $r->parcels;
        }
        $busiest = [];
        foreach (self::busiestHours($steps) as $s) {
            $busiest[$s['area']] = ['from' => sprintf('%02d:00', $s['hour']), 'to' => sprintf('%02d:00', $s['hour'] + 2), 'share' => $s['share']];
        }

        return $busiest === [] ? null : $busiest;
    }

    /** @return list<array{area: string, parcels: int, hour: int, share: float}> each area and the two hours it gets the most */
    private static function busiestHours(array $areas): array
    {
        $out = [];
        foreach ($areas as $area => $hours) {
            $all = array_sum($hours);
            $best = null;
            for ($h = 0; $h < 23; $h++) {
                $n = ($hours[$h] ?? 0) + ($hours[$h + 1] ?? 0);
                if ($best === null || $n > $best[1]) {
                    $best = [$h, $n];
                }
            }
            $out[] = ['area' => $area, 'parcels' => $all, 'hour' => $best[0], 'share' => round($best[1] / $all, 2)];
        }
        usort($out, fn ($a, $b) => [$b['parcels'], $a['area']] <=> [$a['parcels'], $b['area']]);

        return $out;
    }

    /**
     * Riders by hour and square, a middle day. No route. With names, `usual`
     * marks the one square a rider was in on the most days at that hour.
     *
     * @return array{days: int, riders: int, named: bool, hours: array<int, list<array{lat: float, lng: float, riders: float, who?: list<array{name: string, days: int, usual: bool}>}>>}
     */
    private static function locations(Company $company, CarbonImmutable $today, bool $nameRiders): array
    {
        $zone = $company->timezoneName();
        $from = CarbonImmutable::parse($today->subDays(self::LOCATION_DAYS)->toDateString(), $zone)->utc();

        $seen = $days = $riders = [];
        $pings = RiderLocationPing::where('company_id', $company->id)->where('recorded_at', '>=', $from)
            ->where(fn ($q) => $q->whereNull('accuracy')->orWhere('accuracy', '<=', self::MAX_ACCURACY_M))
            ->select(['staff_id', 'lat', 'lng', 'recorded_at'])->toBase()->cursor();
        foreach ($pings as $p) {
            $at = CarbonImmutable::parse($p->recorded_at, 'UTC')->setTimezone($zone);
            $day = $at->toDateString();
            $days[$day] = $riders[$p->staff_id] = true;
            $seen[$at->hour][round((float) $p->lat, self::SQUARE).'|'.round((float) $p->lng, self::SQUARE)][$p->staff_id][$day] = true;
        }

        $names = $nameRiders ? Staff::where('company_id', $company->id)->whereIn('id', array_keys($riders))->pluck('name', 'id')->all() : [];
        $hours = [];
        ksort($seen);
        foreach ($seen as $hour => $squares) {
            $usual = [];
            foreach ($squares as $square => $who) {
                foreach ($who as $id => $on) {
                    if (count($on) > ($usual[$id][1] ?? 0)) {
                        $usual[$id] = [$square, count($on)];
                    }
                }
            }
            foreach ($squares as $square => $who) {
                [$lat, $lng] = explode('|', $square);
                $spot = ['lat' => (float) $lat, 'lng' => (float) $lng, 'riders' => round(array_sum(array_map(count(...), $who)) / count($days), 1)];
                if ($nameRiders) {
                    $spot['who'] = [];
                    foreach ($who as $id => $on) {
                        $spot['who'][] = ['name' => $names[$id] ?? 'Unknown', 'days' => count($on), 'usual' => $usual[$id][0] === $square];
                    }
                    usort($spot['who'], fn ($a, $b) => [$b['days'], $a['name']] <=> [$a['days'], $b['name']]);
                }
                $hours[$hour][] = $spot;
            }
        }

        return ['days' => count($days), 'riders' => count($riders), 'named' => $nameRiders, 'hours' => $hours];
    }

    /** Parcel photos vendors posted in their WhatsApp groups, by hour. Counts only. */
    private static function photos(Company $company, CarbonImmutable $today): array
    {
        $hours = array_fill(0, 24, 0);
        $days = [];
        foreach (LabelPhoto::where('company_id', $company->id)->where('posted_at', '>=', $today->subDays(self::DAYS))->toBase()->pluck('posted_at') as $posted) {
            $at = CarbonImmutable::parse($posted, 'UTC')->setTimezone($company->timezoneName());
            $hours[$at->hour]++;
            $days[$at->toDateString()] = true;
        }

        return ['days' => count($days), 'hours' => $hours];
    }
}
