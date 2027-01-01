<?php

namespace App\Services\Dms;

use App\Models\Company;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Rider COD Check added up over one month: a line for each rider, with their days. */
final class RiderCodMonth
{
    /** @return array<string, mixed> */
    public function for(Company $company, string $month): array
    {
        $companyId = (string) $company->id;
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $from = $start->toDateString();
        $to = min($start->endOfMonth()->toDateString(), $company->today()->toDateString());

        $rows = DmsRiderSettlement::where('company_id', $companyId)
            ->whereDateFrom('date', $from)->whereDateUpTo('date', $to)->orderBy('date')->get();
        $names = Staff::where('company_id', $companyId)->whereIn('id', $rows->pluck('staff_id')->filter()->unique()->values())->pluck('name', 'id');
        $tally = new RiderParcelTally($companyId, $from, $to, RiderStaffMatcher::forCompany($companyId));

        $riders = $rows->toBase()
            ->groupBy(fn ($r) => $r->staff_id ? 'staff:'.$r->staff_id : 'name:'.$r->rider_key)
            ->map(fn (Collection $mine) => $this->rider($mine, $tally, $names))
            // Most missing first, as on the day's list.
            ->sortBy([['difference', 'asc'], ['name', 'asc']])->values();

        $read = $rows->map(fn ($r) => $r->date->toDateString())->unique()->values();
        $missing = [];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            if (! $read->contains($d->toDateString())) {
                $missing[] = $d->toDateString();
            }
        }
        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        return [
            'month' => $month,
            'from' => $from,
            'to' => $to,
            'days_read' => $read->count(),
            'days_missing' => $missing,
            // Set while past days are being read, whichever month they are of.
            'reading' => $config?->riders_history_next === null ? null : [
                'next' => $config->riders_history_next->toDateString(),
                'to' => $config->riders_history_to->toDateString(),
            ],
            'riders' => $riders,
            'totals' => $this->total($riders),
        ];
    }

    /** @return array<string, mixed> */
    private function rider(Collection $rows, RiderParcelTally $tally, Collection $names): array
    {
        $first = $rows->first();
        $days = $rows->map(function (DmsRiderSettlement $r) use ($tally) {
            $date = $r->date->toDateString();
            $of = $tally->of($r->staff_id, $r->rider_key, $date);

            return [
                'date' => $date,
                'submitted' => $of['submitted']['total'] ?? null,
                'parcels_total' => $of['parcels_total'],
                'by_status' => $of['by_status'],
                'delivered_cod' => (float) $r->delivered_cod,
                'handed_total' => (float) $r->handed_total,
                'difference' => (float) $r->difference,
                'status' => $r->status,
                'lowered' => array_map(fn ($l) => $l + ['date' => $date], $of['lowered']),
            ];
        });

        return [
            'key' => $first->staff_id ?: $first->rider_key,
            'name' => $first->staff_id ? ($names[$first->staff_id] ?? $first->rider_name) : $first->rider_name,
            'matched' => (bool) $first->staff_id,
            'days' => $days->values(),
        ] + $this->total($days);
    }

    /** @return array<string, mixed> */
    private function total(Collection $of): array
    {
        $sum = fn (string $field) => round((float) $of->sum($field), 2);

        return [
            'submitted' => (int) $of->sum('submitted'),
            'parcels_total' => (int) $of->sum('parcels_total'),
            'by_status' => collect(RiderParcelTally::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) $of->sum(fn ($d) => $d['by_status'][$s])])->all(),
            'delivered_cod' => $sum('delivered_cod'),
            'handed_total' => $sum('handed_total'),
            'difference' => $sum('difference'),
            'lowered' => $of->flatMap(fn ($d) => $d['lowered'])->values()->all(),
        ];
    }
}
