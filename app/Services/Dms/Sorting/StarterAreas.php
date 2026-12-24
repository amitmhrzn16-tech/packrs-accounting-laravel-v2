<?php

namespace App\Services\Dms\Sorting;

use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\RiderAreaPeriod;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;

/**
 * Fills in the area list once, so nobody types twenty areas by hand.
 *
 * Riders are set by where they really deliver, and only a rider with no area
 * yet whose parcels say so plainly. The rest are named, for a person to set.
 */
final class StarterAreas
{
    /** Fewer parcels than this say little about a rider. */
    private const ENOUGH = 60;

    /** The area with this share of a rider's parcels is theirs, if no other is close. */
    private const MAIN = 0.4;

    private const AHEAD = 1.4;

    /** Nobody with an area of their own is spread this thin: they cover for everyone. */
    private const EVERYWHERE = 0.25;

    /** @return array{areas: int, riders: list<string>, not_set: list<string>} */
    public static function fill(Company $company): array
    {
        return DB::transaction(function () use ($company) {
            Company::whereKey($company->id)->lockForUpdate()->first();
            abort_if(DeliveryArea::where('company_id', $company->id)->exists(), 422, 'There are areas already.');

            $config = config('delivery_areas.areas');
            $ids = [];
            foreach ($config as $name => $area) {
                $ids[$name] = (string) DeliveryArea::create([
                    'company_id' => $company->id, 'name' => $name, 'places' => $area['places'],
                ])->id;
            }
            foreach ($config as $name => $area) {
                DeliveryArea::whereKey($ids[$name])->first()
                    ->update(['cover_area_ids' => array_map(fn ($cover) => $ids[$cover], $area['covers'])]);
            }

            $today = $company->now()->toDateString();
            $delivers = AreaHistory::areasByRider($company->id, $today);
            $set = $not = [];
            foreach (Staff::where('company_id', $company->id)->where('is_active', true)->where('position', 'Rider')
                ->with('areas')->orderBy('name')->get() as $rider) {
                if ($rider->is_relief_rider || $rider->areas->isNotEmpty()) {
                    continue;
                }
                $areas = $delivers[$rider->id] ?? [];
                $parcels = array_sum($areas);
                [$most, $next] = [...array_values($areas), 0, 0];
                $share = $parcels > 0 ? $most / $parcels : 0;

                if ($parcels >= self::ENOUGH && $share >= self::MAIN && $most >= self::AHEAD * $next) {
                    RiderAreaPeriod::change($rider, [array_key_first($areas)], $today);
                    $set[] = $rider->name;
                } elseif ($parcels >= 2 * self::ENOUGH && $share < self::EVERYWHERE) {
                    $rider->update(['is_relief_rider' => true]);
                    $set[] = $rider->name.' (relief)';
                } else {
                    $not[] = $rider->name;
                }
            }

            return ['areas' => count($ids), 'riders' => $set, 'not_set' => $not];
        });
    }
}
