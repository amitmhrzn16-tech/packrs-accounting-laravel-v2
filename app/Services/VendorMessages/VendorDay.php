<?php

namespace App\Services\VendorMessages;

use App\Models\DmsPackage;
use App\Models\DmsRiderAssignment;
use App\Models\DmsVendorAccount;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\VendorName;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One vendor's own parcels, as the DMS has them.
 *
 * Every question starts from the vendor, so a parcel number that belongs to
 * somebody else is simply not found.
 */
class VendorDay
{
    /** Older than this and an open parcel is a matter for the office, not a daily message. */
    public const OPEN_DAYS = 7;

    /** The DMS words for a parcel that waits for the vendor or the receiver to decide. */
    public const DECIDE = [RiderCodGroup::POSTPONED, RiderCodGroup::CALL_NOT_RECEIVED, RiderCodGroup::LOCATION_CHANGE];

    public function __construct(public readonly LateParcels $late) {}

    /** @return Collection<int, DmsVendorAccount> who may have something to hear about that day */
    public function vendors(string $companyId, string $day): Collection
    {
        $names = collect([DmsPackage::class, DmsRiderAssignment::class])->flatMap(
            fn (string $model) => $model::where('company_id', $companyId)
                ->where(fn ($q) => $q->where(fn ($q) => $q->whereDateOn('created_date', $day))
                    ->orWhere(fn ($q) => $q->whereDateOn('delivery_date', $day)))
                ->distinct()->pluck('vendor_name'),
        );
        $open = DmsRiderAssignment::where('company_id', $companyId)->whereIn('cod_group', self::DECIDE)
            ->whereDateFrom('assigned_date', $this->openSince($day))->distinct()->pluck('vendor_name');
        $keys = $names->merge($open)->map(VendorName::key(...))
            ->merge($this->late->newlyLateVendors($companyId, $day))->filter()->unique()->flip();

        return DmsVendorAccount::where('company_id', $companyId)->where('is_active', true)->orderBy('vendor_name')->get()
            ->filter(fn (DmsVendorAccount $a) => $keys->has(VendorName::key($a->vendor_name)))->values();
    }

    /** @return array{entered: int, delivered: int, cod: float, decide: Collection<int, array<string, mixed>>, late: ?Collection<int, array<string, string>>, news: bool} late is null when nobody knows */
    public function summary(DmsVendorAccount $vendor, string $day): array
    {
        $parcels = $this->parcels($vendor, $this->openSince($day));
        $delivered = $parcels->filter(fn ($p) => $p['delivered'] === $day && $p['group'] !== null && ! in_array($p['group'], self::DECIDE, true)
            && $p['group'] !== RiderCodGroup::CANCELLED);

        return [
            'entered' => $parcels->where('created', $day)->count(),
            'delivered' => $delivered->count(),
            // Online payments went to the vendor or to our account, never through the rider.
            'cod' => (float) $delivered->where('group', RiderCodGroup::CASH)->sum('cod'),
            'decide' => $decide = $parcels->whereIn('group', self::DECIDE)->values(),
            'late' => $late = $this->late->of($vendor, $day),
            // The same waiting parcel is no news on the second evening.
            'news' => $delivered->isNotEmpty() || $parcels->contains('created', $day) || $decide->contains('since', $day)
                || ($late !== null && $late->contains(fn ($p) => LateParcels::isNew($p, $day))),
        ];
    }

    /** @return Collection<int, array{number: string, status: string, group: ?string, cod: float, created: ?string, delivered: ?string, since: ?string, seen: CarbonInterface}> newest first */
    public function parcels(DmsVendorAccount $vendor, string $since, ?string $number = null): Collection
    {
        $key = VendorName::key($vendor->vendor_name);

        $rows = collect([DmsPackage::class, DmsRiderAssignment::class])->flatMap(
            fn (string $model) => $model::where('company_id', $vendor->company_id)
                ->where('vendor_name', 'like', addcslashes(VendorName::withoutBranch($vendor->vendor_name), '%_\\').'%')
                ->when($number, fn ($q) => $q->where('package_number', $number))
                ->when(! $number, fn ($q) => $q->where(fn ($q) => $q->where(fn ($q) => $q->whereDateFrom('created_date', $since))
                    ->orWhere(fn ($q) => $q->whereDateFrom('delivery_date', $since))))
                ->get()
                // "Kids" must not read "Kids Closet": the query only narrows.
                ->filter(fn ($p) => VendorName::key($p->vendor_name) === $key)
                ->map(fn ($p) => [
                    'number' => (string) $p->package_number,
                    'status' => trim((string) $p->status),
                    'group' => RiderCodGroup::forStatus($p->status),
                    'cod' => (float) $p->cod_amount,
                    'created' => $p->created_date?->toDateString(),
                    'delivered' => $p->delivery_date?->toDateString(),
                    'since' => $p->assigned_date?->toDateString(),
                    'seen' => $p->last_seen_at ?? $p->updated_at,
                ]),
        );

        // The same parcel is in both lists. The one read last has the right
        // status, but only one of them may carry the delivery date.
        return $rows->groupBy('number')->map(function (Collection $same) {
            $last = $same->sortByDesc('seen')->first();

            return ['delivered' => $last['delivered'] ?? $same->pluck('delivered')->filter()->first()] + $last;
        })->sortByDesc('created')->values();
    }

    private function openSince(string $day): string
    {
        return date('Y-m-d', strtotime("{$day} -".self::OPEN_DAYS.' days'));
    }
}
