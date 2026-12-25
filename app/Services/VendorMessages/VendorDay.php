<?php

namespace App\Services\VendorMessages;

use App\Models\DmsPackage;
use App\Models\DmsRiderAssignment;
use App\Models\DmsVendorAccount;
use App\Models\VendorMessageSettings;
use App\Models\VendorParcel;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\VendorName;
use Illuminate\Support\Collection;

/**
 * One vendor's own figures, from the last evening count, and where one of
 * their parcels is.
 *
 * Every question starts from the vendor, so a parcel number that belongs to
 * somebody else is simply not found.
 */
class VendorDay
{
    /** The DMS words for a parcel that waits for the vendor or the receiver to decide. */
    public const DECIDE = [RiderCodGroup::POSTPONED, RiderCodGroup::CALL_NOT_RECEIVED, RiderCodGroup::LOCATION_CHANGE];

    public function __construct(private readonly EveningCount $count) {}

    /** @return Collection<int, DmsVendorAccount> who has something to hear about the last count */
    public function vendors(VendorMessageSettings $s): Collection
    {
        $day = $s->counted_on->toDateString();
        $late = EveningCount::daysBefore($day, EveningCount::LATE_DAYS);
        // The same waiting parcel is no news on the second evening, and a late one only on the first.
        $keys = VendorParcel::where('company_id', $s->company_id)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereDateOn('new_on', $day))
                ->orWhere(fn ($q) => $q->whereDateOn('delivered_on', $day))
                ->orWhere(fn ($q) => $q->where('is_open', true)->whereDateFrom('since', $late)))
            ->get(['vendor_key', 'status', 'since', 'is_open', 'new_on', 'delivered_on'])
            ->filter(fn (VendorParcel $p) => ! $p->is_open || $p->new_on?->toDateString() === $day
                || ($p->since->toDateString() === $day && self::waits($p))
                || ($p->since->toDateString() === $late && $this->lateKnown($s) && self::stands($p)))
            ->pluck('vendor_key')->unique()->flip();

        return DmsVendorAccount::where('company_id', $s->company_id)->where('is_active', true)->orderBy('vendor_name')->get()
            ->filter(fn (DmsVendorAccount $a) => $keys->has(VendorName::key($a->vendor_name)))->values();
    }

    /**
     * Counted since the count before, not since midnight: see EveningCount.
     *
     * @return array{entered: int, delivered: int, cod: float, decide: Collection<int, VendorParcel>, late: ?Collection<int, VendorParcel>}
     *                                                                                                                                      late is null until parcels have been watched long enough
     */
    public function summary(VendorMessageSettings $s, DmsVendorAccount $vendor): array
    {
        $day = $s->counted_on->toDateString();
        $parcels = VendorParcel::where('company_id', $s->company_id)->where('vendor_key', VendorName::key($vendor->vendor_name))
            ->orderBy('since')->orderBy('package_number')->get();
        $delivered = $parcels->filter(fn (VendorParcel $p) => $p->delivered_on?->toDateString() === $day);
        $open = $parcels->where('is_open', true);

        return [
            'entered' => $parcels->filter(fn (VendorParcel $p) => $p->new_on?->toDateString() === $day)->count(),
            'delivered' => $delivered->count(),
            'cod' => (float) $delivered->sum('cod'),
            'decide' => $open->filter(self::waits(...))->values(),
            'late' => $this->lateKnown($s) ? $open->filter(fn (VendorParcel $p) => self::stands($p)
                && $p->since->toDateString() <= EveningCount::daysBefore($day, EveningCount::LATE_DAYS))->values() : null,
        ];
    }

    /**
     * One parcel of this vendor, or null.
     *
     * @return array{number: string, status: string, group: ?string}|null
     */
    public function parcel(DmsVendorAccount $vendor, string $number): ?array
    {
        $key = VendorName::key($vendor->vendor_name);
        // The one read last has the right status.
        $last = collect([DmsPackage::class, DmsRiderAssignment::class])
            ->flatMap(fn (string $model) => $model::where('company_id', $vendor->company_id)->where('package_number', $number)->get()
                ->filter(fn ($p) => VendorName::key($p->vendor_name) === $key)
                ->map(fn ($p) => ['status' => (string) $p->status, 'seen' => $p->last_seen_at ?? $p->updated_at]))
            ->concat(VendorParcel::where('company_id', $vendor->company_id)->where('package_number', $number)->where('vendor_key', $key)->get()
                ->map(fn (VendorParcel $p) => ['status' => $p->status, 'seen' => $p->updated_at]))
            ->sortByDesc('seen')->first();
        if ($last === null) {
            return null;
        }
        $status = trim($last['status']);
        // Nepal Can Move carries it, and its own word is hours ahead of the DMS.
        $ncm = RiderCodGroup::forStatus($status) === null ? ($this->count->ncm($vendor->company_id, [$number])[$number]['status'] ?? null) : null;

        return ['number' => $number, 'status' => $ncm ?? $status, 'group' => RiderCodGroup::forStatus($status)];
    }

    private static function waits(VendorParcel $p): bool
    {
        return in_array(RiderCodGroup::forStatus($p->status), self::DECIDE, true);
    }

    /** "In Transit" alone means that NCM doesn't know it, so nobody can say that it stands still. */
    private static function stands(VendorParcel $p): bool
    {
        return $p->status !== EveningCount::COMING_BACK && mb_strtolower($p->status) !== 'in transit';
    }

    private function lateKnown(VendorMessageSettings $s): bool
    {
        return $s->count_first_on !== null
            && $s->count_first_on->toDateString() <= EveningCount::daysBefore($s->counted_on->toDateString(), EveningCount::LATE_DAYS);
    }
}
