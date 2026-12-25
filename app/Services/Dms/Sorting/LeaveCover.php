<?php

namespace App\Services\Dms\Sorting;

use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\DmsRiderAssignment;
use App\Models\LeaveRequest;
use App\Models\ParcelSortingSetting;
use App\Services\Dms\RiderCodGroup;
use Carbon\CarbonImmutable;

/**
 * What a rider's leave does to deliveries, for whoever decides it.
 *
 * For each day asked for: how many parcels the area usually has, who would
 * cover, how much room they have, and so how many would wait. It advises and
 * never decides.
 */
final class LeaveCover
{
    private const MAX_DAYS = 14;

    /** @return array{has_area: bool, area?: string, usual?: int, holding?: int, days?: list<array<string, mixed>>} */
    public static function check(LeaveRequest $leave): array
    {
        $staff = $leave->staff;
        $own = $staff?->areas->map(fn ($a) => (string) $a->id)->all() ?? [];
        if ($own === []) {
            return ['has_area' => false];
        }

        $company = Company::findOrFail($leave->company_id);
        $today = CarbonImmutable::now($company->timezoneName())->toDateString();
        $history = AreaHistory::forCompany($company->id, $today);
        $areas = DeliveryArea::where('company_id', $company->id)->get()->keyBy('id');
        $max = ParcelSortingSetting::for($company->id)->max_per_rider;

        $days = [];
        $from = CarbonImmutable::parse($leave->start_date->toDateString());
        for ($i = 0; $i < self::MAX_DAYS && $from->addDays($i)->toDateString() <= $leave->end_date->toDateString(); $i++) {
            $date = $from->addDays($i)->toDateString();
            $days[] = ['date' => $date] + self::day(
                RidersIn::on($company, $date, (string) $staff->id), $own, $history,
                $areas->map(fn ($a) => array_map('strval', $a->cover_area_ids ?? []))->all(),
                $max, (string) $staff->id,
            );
        }

        return [
            'has_area' => true,
            'area' => $staff->areas->pluck('name')->implode(', '),
            'usual' => (int) round(array_sum(array_intersect_key($history->perDay, array_flip($own)))),
            // Parcels with the rider now, to hand back before they go.
            'holding' => DmsRiderAssignment::where('company_id', $company->id)
                ->where('staff_id', $staff->id)
                ->whereIn('cod_group', RiderCodGroup::OPEN_GROUPS)
                ->count(),
            'days' => $days,
        ];
    }

    /**
     * @param  list<string>  $leaving  the areas of whoever asks for leave
     * @param  array<string, list<string>>  $chosen
     * @return array{away: list<string>, covers: list<array{name: string, takes: int}>, waits: int, verdict: string}
     */
    private static function day(RidersIn $riders, array $leaving, AreaHistory $history, array $chosen, int $max, string $leaver): array
    {
        $riding = array_count_values(array_merge(...array_column($riders->in, 'areas')));
        $emptyAreas = array_values(array_unique(array_filter(
            array_merge(...array_column($riders->away, 'areas')),
            fn ($a) => ! isset($riding[$a]),
        )));

        // An ordinary day's parcels for every area with nobody in, planned the
        // way the sorter would. Home parcels are taken off each rider's room.
        $parcels = [];
        foreach ($emptyAreas as $area) {
            for ($n = 0; $n < (int) round($history->perDay[$area] ?? 0); $n++) {
                $parcels[] = ['id' => "{$area}#{$n}", 'area' => $area, 'sure' => true, 'shares' => [],
                    'waited' => 0, 'urgent' => false, 'booked' => sprintf('%04d', $n)];
            }
        }
        $in = $names = [];
        foreach ($riders->in as $r) {
            $names[$r['id']] = $r['name'];
            $busy = array_sum(array_map(fn ($a) => ($history->perDay[$a] ?? 0) / $riding[$a], $r['areas']));
            $room = ($r['half'] ? intdiv($max, 2) : $max) - (int) round($busy);
            if ($room > 0) {
                $in[] = ['id' => $r['id'], 'areas' => $r['areas'], 'room' => $room];
            }
        }

        $takes = [];
        $waits = 0;
        foreach (LoadPlanner::plan($parcels, $in, $history->neighbours, $chosen) as $id => $to) {
            if (! in_array(strstr($id, '#', true), $leaving, true)) {
                continue;
            }
            $to['rider'] === null ? $waits++ : $takes[$to['rider']] = ($takes[$to['rider']] ?? 0) + 1;
        }
        arsort($takes);

        return [
            'away' => array_values(array_map(fn ($r) => $r['name'],
                array_filter($riders->away, fn ($r) => $r['id'] !== $leaver))),
            'covers' => array_map(fn ($id, $n) => ['name' => $names[$id], 'takes' => $n], array_keys($takes), $takes),
            'waits' => $waits,
            'verdict' => $waits === 0 ? 'ok' : ($takes === [] ? 'none' : 'short'),
        ];
    }
}
