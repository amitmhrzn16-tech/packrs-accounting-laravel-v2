<?php

namespace App\Services\Dms\Sorting;

use App\Models\DmsRiderAssignment;
use App\Models\ParcelSortingSetting;
use App\Models\RiderDispatch;
use App\Models\SortedParcel;
use Carbon\CarbonImmutable;

/**
 * Picks the parcels the app would hand to a rider without asking anybody, and
 * keeps score against the rider the team chose.
 *
 * Practice only. Handing a parcel over in the DMS is a write to live
 * deliveries, and is not built until its request has been tried on one parcel
 * with the owner's yes.
 */
final class DispatchPractice
{
    public const OFF = 'off';

    public const PRACTICE = 'practice';

    /** A place seen fewer times than this is not known well enough, however one-sided it looks. */
    private const SEEN = 5;

    /** @return int parcels it would have handed over in this run */
    public function run(ParcelSortingSetting $setting, CarbonImmutable $local): int
    {
        if ($setting->dispatch_mode !== self::PRACTICE) {
            return 0;
        }

        $company = (string) $setting->company_id;
        $today = $local->toDateString();
        $room = $setting->dispatch_daily_limit
            - RiderDispatch::where('company_id', $company)->whereDateOn('day', $today)->count();
        if ($room <= 0) {
            return 0;
        }

        // The rider of the area only. Cover for a rider on leave, and
        // anything a person placed, stays with people.
        $parcels = SortedParcel::where('company_id', $company)->where('is_open', true)
            ->whereDateOn('sorted_for', $today)
            ->where('result', LoadPlanner::HOME)->whereNull('chosen_by')->whereNotNull('staff_id')
            ->where('sureness', '>=', $setting->dispatch_sure)->where('seen', '>=', self::SEEN)
            ->whereNotIn('tracking', RiderDispatch::where('company_id', $company)->select('tracking'))
            ->orderByDesc('sureness')->orderByDesc('seen')->orderBy('tracking')
            ->limit($room)->get();

        foreach ($parcels as $p) {
            RiderDispatch::create([
                'company_id' => $company, 'tracking' => $p->tracking, 'staff_id' => $p->staff_id,
                'area_id' => $p->area_id, 'sureness' => $p->sureness, 'day' => $today,
            ]);
        }

        return $parcels->count();
    }

    /**
     * The last 14 days: how often the team chose the same rider, and the ones
     * where they did not.
     *
     * @return array{picked: int, checked: int, same: int, different: list<array<string, mixed>>}
     */
    public function score(string $companyId): array
    {
        $rows = RiderDispatch::with(['staff:id,name', 'area:id,name'])
            ->where('company_id', $companyId)
            ->whereDateFrom('day', now()->subDays(14)->toDateString())
            ->orderByDesc('day')->orderBy('tracking')->get();
        $given = DmsRiderAssignment::where('company_id', $companyId)
            ->whereIn('package_number', $rows->pluck('tracking'))->whereNotNull('staff_id')
            ->get(['package_number', 'staff_id', 'rider_name'])->keyBy('package_number');

        $checked = $rows->filter(fn ($r) => $given->has($r->tracking));
        $different = $checked->filter(fn ($r) => (string) $given[$r->tracking]->staff_id !== (string) $r->staff_id);

        return [
            'picked' => $rows->count(),
            'checked' => $checked->count(),
            'same' => $checked->count() - $different->count(),
            'different' => $different->take(50)->map(fn ($r) => [
                'tracking' => $r->tracking, 'day' => $r->day->toDateString(), 'area' => $r->area?->name,
                'ours' => $r->staff?->name, 'theirs' => $given[$r->tracking]->rider_name,
            ])->values()->all(),
        ];
    }
}
