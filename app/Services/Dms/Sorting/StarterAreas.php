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
 * A rider is set only when exactly one active rider has the name, and only
 * when they have no area yet. The rest are named, for a person to set.
 */
final class StarterAreas
{
    /** @return array{areas: int, riders: list<string>, not_set: list<string>} */
    public static function fill(Company $company): array
    {
        return DB::transaction(function () use ($company) {
            Company::whereKey($company->id)->lockForUpdate()->first();
            abort_if(DeliveryArea::where('company_id', $company->id)->exists(), 422, 'There are areas already.');

            $config = config('delivery_areas');
            $ids = [];
            foreach ($config['areas'] as $name => $area) {
                $ids[$name] = (string) DeliveryArea::create([
                    'company_id' => $company->id, 'name' => $name, 'places' => $area['places'],
                ])->id;
            }

            $today = $company->now()->toDateString();
            $staff = Staff::where('company_id', $company->id)->where('is_active', true)->where('position', 'Rider')->get()
                ->groupBy(fn (Staff $s) => self::plain($s->name));
            $set = $not = [];

            foreach ($config['areas'] as $name => $area) {
                DeliveryArea::whereKey($ids[$name])->first()
                    ->update(['cover_area_ids' => array_map(fn ($cover) => $ids[$cover], $area['covers'])]);

                foreach ($area['riders'] as $rider) {
                    $one = self::only($staff, $rider);
                    if ($one === null) {
                        $not[] = $rider;

                        continue;
                    }
                    $one->update(['delivery_area_id' => $ids[$name]]);
                    RiderAreaPeriod::change($one, $ids[$name], $today);
                    $set[] = $one->name;
                }
            }

            foreach ($config['relief'] as $rider) {
                $one = self::only($staff, $rider);
                $one?->update(['is_relief_rider' => true]);
                $one === null ? $not[] = $rider : $set[] = $one->name;
            }

            return ['areas' => count($ids), 'riders' => $set, 'not_set' => $not];
        });
    }

    private static function only($staff, string $name): ?Staff
    {
        $found = $staff->get(self::plain($name));

        return $found?->count() === 1 && $found[0]->delivery_area_id === null && ! $found[0]->is_relief_rider ? $found[0] : null;
    }

    private static function plain(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? $name));
    }
}
