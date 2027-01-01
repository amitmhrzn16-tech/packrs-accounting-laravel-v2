<?php

namespace App\Services;

use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\ExpenseVoucher;
use App\Models\Staff;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderDay;
use App\Services\Dms\RiderHandIn;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A rider's claim beside the parcels the DMS shows for them, on the voucher's
 * day and on the days before it.
 *
 * {@see RiderUsualExpense} says a claim is above usual. This says what the
 * rider did that day, so whoever decides can see whether more work explains it.
 * It decides nothing and changes nothing: an admin still has to approve.
 *
 * Read from stored parcels. A day the DMS was never read for has null counts,
 * which is not the same as a day with no parcels.
 */
class RiderClaimDeliveries
{
    /** Earlier days listed. The usual figures use all of the 90 days. */
    private const DAYS_SHOWN = 10;

    /**
     * @return array<string, mixed>|null null when the voucher has no rider to compare
     */
    public function for(ExpenseVoucher $voucher, bool $withParcels = false): ?array
    {
        $claims = app(RiderUsualExpense::class)->daysBeside($voucher);
        if ($claims === null) {
            return null;
        }

        $staff = $voucher->staff;
        $date = $voucher->date->toDateString();
        $from = CarbonImmutable::parse($date)->subDays(RiderUsualExpense::WINDOW_DAYS)->toDateString();

        $own = new RiderDay($staff, $date);
        $linked = $own->isLinked();
        $counts = $linked ? $this->counts($staff, $from, $date) : collect();
        $read = $linked ? $this->daysRead((string) $staff->company_id, $from, $date) : [];

        // Rider COD Check's own figures, for whoever may open that page.
        $cod = $withParcels ? DmsRiderSettlement::where('company_id', $staff->company_id)->where('staff_id', $staff->id)
            ->whereDateFrom('date', $from)->whereDateUpTo('date', $date)->get()->toBase()
            ->groupBy(fn ($s) => $s->date->toDateString())
            ->map(fn ($of) => [
                'delivered' => round((float) $of->sum('delivered_cod'), 2),
                'handed_in' => round((float) $of->sum('handed_total'), 2),
                'difference' => round((float) $of->sum('difference'), 2),
            ]) : collect();

        $row = function (string $day, float $claimed) use ($counts, $read, $cod) {
            $of = $counts->get($day) ?? (isset($read[$day]) ? ['delivered' => 0, 'back' => 0, 'out' => 0] : null);

            return [
                'date' => $day,
                'claimed' => $claimed,
                'delivered' => $of['delivered'] ?? null,
                'returned' => $of['back'] ?? null,
                'still_out' => $of['out'] ?? null,
                'per_parcel' => ($of['delivered'] ?? 0) > 0 && $claimed > 0 ? round($claimed / $of['delivered'], 2) : null,
                'cod' => $cod->get($day),
            ];
        };

        // Every earlier day with a claim of this kind, or with parcels: a day
        // of many parcels and no claim says as much as the others.
        $earlier = collect(array_keys($claims['earlier']))->concat($counts->keys())->unique()
            ->filter(fn ($day) => $day < $date)->sortDesc()->values()
            ->map(fn ($day) => $row($day, $claims['earlier'][$day] ?? 0.0));

        // Only days with a claim: they are the ones the usual amount is from.
        $compared = $earlier->filter(fn ($d) => $d['claimed'] > 0 && $d['delivered'] !== null);
        $usually = fn (Collection $values) => $values->count() >= RiderUsualExpense::MIN_DAYS
            ? RiderUsualExpense::median($values->map(fn ($v) => (float) $v)->values()->all()) : null;

        return [
            'label' => $claims['label'],
            'linked' => $linked,
            'day' => $row($date, $claims['claimed']),
            // False while the day, or the last reading of it, is not over.
            'read_whole' => $linked && (new RiderHandIn($staff))->readWhole($date),
            'usual' => [
                'claimed' => $claims['usual'],
                'delivered' => $usually($compared->pluck('delivered')),
                'per_parcel' => $usually($compared->pluck('per_parcel')->filter()),
                'days' => $compared->count(),
            ],
            'earlier' => $earlier->take(self::DAYS_SHOWN)->all(),
            'parcels' => $withParcels ? $own->parcels()->map(fn ($p) => [
                'tracking' => $p->package_number,
                'vendor' => $p->vendor_name,
                'address' => $p->customer_address,
                'cod' => (float) $p->cod_amount,
                'status' => $p->status,
                'state' => RiderDay::state($p),
            ])->all() : null,
        ];
    }

    /** @return Collection<string, array{delivered: int, back: int, out: int}> by date */
    private function counts(Staff $staff, string $from, string $to): Collection
    {
        return DmsRiderAssignment::where('company_id', $staff->company_id)
            ->where('staff_id', $staff->id)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', '!=', RiderCodGroup::MOVED_ON))
            ->whereDateFrom('assigned_date', $from)
            ->whereDateUpTo('assigned_date', $to)
            ->get(['id', 'assigned_date', 'cod_group', 'status'])
            ->toBase()
            ->groupBy(fn ($p) => $p->assigned_date->toDateString())
            ->map(fn ($day) => $day->countBy(fn ($p) => RiderDay::state($p))->all() + ['delivered' => 0, 'back' => 0, 'out' => 0]);
    }

    /**
     * Days the DMS was read for riders at all, from any rider's finished
     * parcels. One still out is read whatever its date, so it does not count.
     *
     * @return array<string, int> keyed by date
     */
    private function daysRead(string $companyId, string $from, string $to): array
    {
        return DmsRiderAssignment::where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhereIn('cod_group', [RiderCodGroup::CASH, ...RiderCodGroup::DAY_GROUPS]))
            ->whereDateFrom('assigned_date', $from)
            ->whereDateUpTo('assigned_date', $to)
            ->distinct()
            ->pluck('assigned_date')
            ->mapWithKeys(fn ($day) => [CarbonImmutable::parse($day)->toDateString() => 1])
            ->all();
    }
}
