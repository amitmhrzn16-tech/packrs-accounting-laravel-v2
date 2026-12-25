<?php

namespace App\Services\Dms;

use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\RiderDmsCheck;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One rider's parcels on one day, as the DMS last showed them, and what their
 * collection for that day should come to.
 *
 * Read from stored rows and always through one staff member, so nobody can
 * reach another rider's parcels from here.
 */
final class RiderDay
{
    /** How far back an open parcel, or one not handed in, is still listed. */
    private const LOOK_BACK = 30;

    /** Days either side of the date that a parcel can be added from. */
    private const NEARBY = 7;

    public function __construct(private readonly Staff $staff, private readonly string $date) {}

    /** Every parcel of the day: still out, delivered, or brought back. */
    public function parcels(): Collection
    {
        return $this->query()->whereDateOn('assigned_date', $this->date)->get()
            ->sortBy(fn ($p) => [$this->order($p), $p->package_number])->values();
    }

    /** Still with the rider from an earlier day. */
    public function stillOut(): Collection
    {
        return $this->query()
            ->whereDateFrom('assigned_date', $this->day(-self::LOOK_BACK))
            ->whereDateBefore('assigned_date', $this->date)
            ->orderBy('assigned_date')->get()
            ->filter(fn ($p) => self::state($p) === 'out')->values();
    }

    /**
     * What the collection form fills in by itself.
     *
     * A parcel still out is neither delivered nor returned, so it is counted
     * on its own and not in the total, the parcel amount or what came back.
     *
     * @param  list<string>  $also  parcels from other days handed in with this one
     * @return array{parcels: Collection, total_parcels: int, parcel_amount: float, delivery_count: int, return_count: int, return_amount: float, cod_amount: float, out_count: int, out_amount: float}
     */
    public function collection(array $also = []): array
    {
        $day = $this->parcels()->whereNull('daily_collection_id');
        $also = $this->nearby()->whereIn('package_number', $also);
        $delivered = $day->filter(fn ($p) => self::state($p) === 'delivered')->concat($also);
        $back = $day->filter(fn ($p) => self::state($p) === 'back');
        $out = $day->filter(fn ($p) => self::state($p) === 'out');
        $cod = round($delivered->sum(fn ($p) => self::cash($p)), 2);
        $returned = round($back->sum(fn ($p) => (float) $p->cod_amount), 2);

        return [
            'parcels' => $delivered,
            'total_parcels' => $delivered->count() + $back->count(),
            'parcel_amount' => round($cod + $returned, 2),
            'delivery_count' => $delivered->count(),
            'return_count' => $back->count(),
            'return_amount' => $returned,
            'cod_amount' => $cod,
            'out_count' => $out->count(),
            'out_amount' => round($out->sum(fn ($p) => (float) $p->cod_amount), 2),
        ];
    }

    /** Parcels delivered that day, prepaid ones too. */
    public function deliveredCount(): int
    {
        return $this->parcels()->filter(fn ($p) => self::isDelivered($p))->count();
    }

    /** Cash the DMS shows collected on a day close by and not handed in yet. */
    public function nearby(): Collection
    {
        $from = max($this->day(-self::NEARBY), (string) self::matchFrom((string) $this->staff->company_id));

        return $this->query()
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', RiderCodGroup::CASH))
            ->where('is_delivered', true)
            ->whereNull('daily_collection_id')
            ->whereDateFrom('assigned_date', $from)
            ->whereDateUpTo('assigned_date', $this->day(self::NEARBY))
            ->orderBy('assigned_date')->get()
            ->reject(fn ($p) => $p->assigned_date->toDateString() === $this->date)->values();
    }

    /** Does the DMS know this person as a rider at all? */
    public function isLinked(): bool
    {
        return $this->query()->exists();
    }

    /** When the DMS was last read for this rider's day. */
    public function readAt(): ?string
    {
        $own = RiderDmsCheck::where('staff_id', $this->staff->id)->whereDateOn('date', $this->date)
            ->whereNull('error')->max('finished_at');
        $all = $this->query()->whereDateOn('assigned_date', $this->date)->max('last_seen_at');
        $last = collect([$own, $all])->filter()->max();

        return $last ? CarbonImmutable::parse($last)->toIso8601String() : null;
    }

    /** Collections from this day on have to match. Null while the check is off. */
    public static function matchFrom(string $companyId): ?string
    {
        return DmsSyncConfig::where('company_id', $companyId)->first()?->collection_match_from?->toDateString();
    }

    public static function isDelivered(DmsRiderAssignment $p): bool
    {
        return self::state($p) === 'delivered';
    }

    /** out, delivered or back */
    public static function state(DmsRiderAssignment $p): string
    {
        $group = $p->cod_group === RiderCodGroup::PREPAID ? RiderCodGroup::forStatus($p->status) : ($p->cod_group ?? RiderCodGroup::CASH);

        return match (true) {
            in_array($group, [RiderCodGroup::CASH, RiderCodGroup::ONLINE_PAY, RiderCodGroup::ONLINE_PAY_VENDOR], true) => 'delivered',
            in_array($group, RiderCodGroup::OPEN_GROUPS, true) => 'out',
            default => 'back',
        };
    }

    /** What the rider holds in cash or Fonepay for a parcel. */
    private static function cash(DmsRiderAssignment $p): float
    {
        return in_array($p->cod_group, [null, RiderCodGroup::CASH], true) ? (float) $p->cod_amount : 0.0;
    }

    private function order(DmsRiderAssignment $p): int
    {
        return ['out' => 0, 'delivered' => 1, 'back' => 2][self::state($p)];
    }

    private function query(): Builder
    {
        return DmsRiderAssignment::where('company_id', $this->staff->company_id)
            ->where('staff_id', $this->staff->id)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', '!=', RiderCodGroup::MOVED_ON));
    }

    private function day(int $offset): string
    {
        return CarbonImmutable::parse($this->date)->addDays($offset)->toDateString();
    }
}
