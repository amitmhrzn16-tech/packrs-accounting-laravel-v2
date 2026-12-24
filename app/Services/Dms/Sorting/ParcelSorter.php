<?php

namespace App\Services\Dms\Sorting;

use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\ParcelSortingSetting;
use App\Models\SortedParcel;
use App\Services\Dms\StatusReport\StatusReportPackage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Gives each new parcel a rider and a reason, and stores both.
 *
 * Runs again and again through the day: every time, parcels nobody has placed
 * by hand are sorted afresh, so a leave approved at noon moves its parcels.
 * It writes to our own table only. The DMS is told by a person.
 */
final class ParcelSorter
{
    /** The office hands parcels to riders at about 2 PM. After this, sort for tomorrow. */
    private const CUT_OFF = '14:30';

    /**
     * @param  StatusReportPackage[]  $packages  every inside-valley parcel no rider has yet
     * @return array<string, int> result => parcels
     */
    public function sort(Company $company, array $packages, CarbonImmutable $now): array
    {
        $local = $now->setTimezone($company->timezoneName());
        $for = $local->format('H:i') < self::CUT_OFF ? $local->toDateString() : $local->addDay()->toDateString();

        $history = AreaHistory::forCompany($company->id, $local->toDateString());
        $areas = DeliveryArea::where('company_id', $company->id)->get()->keyBy('id');
        $riders = RidersIn::on($company, $for);
        $max = ParcelSortingSetting::for($company->id)->max_per_rider;
        $names = array_column([...$riders->in, ...$riders->away], 'name', 'id');

        $old = SortedParcel::where('company_id', $company->id)
            ->whereIn('tracking', array_map(fn ($p) => $p->tracking, $packages))
            ->get()->keyBy('tracking');

        // What people have already placed takes up room first.
        $taken = $old->whereNotNull('chosen_by')->whereNotNull('staff_id')->countBy('staff_id');

        $asked = $matches = [];
        foreach ($packages as $p) {
            $was = $old->get($p->tracking);
            if ($was?->chosen_by !== null) {
                continue;
            }
            $m = $matches[$p->tracking] = $history->matcher->match($p->address);
            $asked[] = [
                'id' => $p->tracking,
                'area' => $m->area,
                'sure' => $m->isSure(),
                'shares' => $m->shares,
                'waited' => $this->waited($was, $for),
                'urgent' => (bool) preg_match('/\b(deli(very)?\s+today|urgent|today)\b/i', $p->address),
                'booked' => $p->createdAt?->format('Y-m-d'),
            ];
        }

        $plan = LoadPlanner::plan(
            $asked,
            array_map(fn ($r) => [
                'id' => $r['id'], 'areas' => $r['areas'],
                'room' => max(1, ($r['half'] ? intdiv($max, 2) : $max) - (int) ($taken[$r['id']] ?? 0)),
            ], $riders->in),
            $history->neighbours,
            $areas->map(fn ($a) => array_map('strval', $a->cover_area_ids ?? []))->all(),
        );
        $waited = array_column($asked, 'waited', 'id');

        $counts = [LoadPlanner::HOME => 0, LoadPlanner::COVER => 0, LoadPlanner::WAIT => 0, LoadPlanner::PERSON => 0];

        DB::transaction(function () use ($company, $packages, $old, $plan, $matches, $areas, $riders, $names, $waited, $for, &$counts) {
            foreach ($packages as $p) {
                $facts = [
                    'dms_url' => $p->url ?: null,
                    'dms_status' => $p->status,
                    'vendor_name' => $p->vendor ?: null,
                    'customer_name' => $p->customer ?: null,
                    'customer_phone' => $p->phone ?: null,
                    'customer_address' => $p->address ?: null,
                    'amount' => preg_match('/\d[\d,]*(\.\d+)?/', $p->amount, $n) ? str_replace(',', '', $n[0]) : null,
                    'booked_on' => $p->createdAt?->format('Y-m-d'),
                    'sorted_for' => $for,
                    'is_open' => true,
                ];

                $was = $old->get($p->tracking);
                if ($was?->chosen_by !== null) {
                    $was->update($facts);

                    continue;
                }

                $to = $plan[$p->tracking];
                $m = $matches[$p->tracking];
                $counts[$to['result']]++;

                SortedParcel::updateOrCreate(
                    ['company_id' => $company->id, 'tracking' => $p->tracking],
                    $facts + [
                        'area_id' => $m->area,
                        'staff_id' => $to['rider'],
                        'result' => $to['result'],
                        'reason' => mb_substr($this->reason($to, $m, $areas, $riders, $names), 0, 500),
                        'sureness' => round($m->sureness, 3),
                        'seen' => $m->of,
                        'days_waited' => $waited[$p->tracking],
                    ],
                );
            }

            // Gone from the list: a rider has it now, or it was cancelled.
            SortedParcel::where('company_id', $company->id)->where('is_open', true)
                ->whereNotIn('tracking', array_map(fn ($p) => $p->tracking, $packages))
                ->update(['is_open' => false]);
        });

        return $counts;
    }

    /** Days this parcel has already been told to wait. */
    private function waited(?SortedParcel $was, string $for): int
    {
        if ($was === null) {
            return 0;
        }

        return $was->result === LoadPlanner::WAIT && $was->sorted_for->toDateString() < $for
            ? $was->days_waited + 1
            : $was->days_waited;
    }

    private function reason(array $to, AreaMatch $m, $areas, RidersIn $riders, array $names): string
    {
        $areaName = fn (?string $id): string => $areas->get($id)?->name ?? 'an area that was removed';

        if ($to['result'] === LoadPlanner::PERSON) {
            if ($m->place === null) {
                return $m->reason();
            }
            $two = array_slice(array_keys($m->shares), 0, 2);

            return 'Not sure: could be '.implode(' or ', array_map($areaName, $two)).'.';
        }

        if ($to['result'] === LoadPlanner::HOME) {
            return ucfirst($m->reason()).'.';
        }

        $away = array_column(array_filter($riders->away, fn ($r) => in_array($m->area, $r['areas'], true)), 'name');
        $why = $away === []
            ? 'No rider holds '.$areaName($m->area).'.'
            : implode(' and ', $away).(count($away) > 1 ? ' are' : ' is').' away.';

        return $to['result'] === LoadPlanner::COVER
            ? "{$why} {$names[$to['rider']]} covers. ".ucfirst($m->reason()).'.'
            : "{$why} The riders nearby are full, so it waits a day and goes first.";
    }
}
