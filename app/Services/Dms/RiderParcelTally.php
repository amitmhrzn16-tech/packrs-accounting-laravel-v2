<?php

namespace App\Services\Dms;

use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use Carbon\CarbonImmutable;

/**
 * Each rider's day on Rider COD Check, in parcels: how many the rider
 * submitted, how many the DMS has with each final status, and the ones whose
 * amount the DMS lowered after counting them as the rider's cash.
 *
 * Read from stored rows. It compares and changes nothing.
 */
final class RiderParcelTally
{
    /** Final statuses, in the order the page lists them. */
    public const STATUSES = ['delivered', RiderCodGroup::ONLINE_PAY, RiderCodGroup::ONLINE_PAY_VENDOR, RiderCodGroup::CANCELLED, RiderCodGroup::PREPAID];

    /** @var array<string, array<string, mixed>> by person and day */
    private array $days = [];

    public function __construct(string $companyId, string $from, string $to, RiderStaffMatcher $matcher)
    {
        $sent = DailyCollection::where('company_id', $companyId)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $from)->whereDateUpTo('date', $to)
            ->get(['staff_id', 'date', 'total_parcels', 'delivery_count', 'return_count', 'created_at'])->toBase()
            ->groupBy(fn ($c) => self::key((string) $c->staff_id, '', $c->date->toDateString()));
        foreach ($sent as $key => $some) {
            $this->days[$key] = self::blank();
            $this->days[$key]['submitted'] = [
                'total' => (int) $some->sum('total_parcels'),
                'delivered' => (int) $some->sum('delivery_count'),
                'returned' => (int) $some->sum('return_count'),
                'at' => $some->min('created_at')?->toIso8601String(),
            ];
        }

        $who = [];
        $parcels = DmsRiderAssignment::where('company_id', $companyId)
            ->whereDateFrom('assigned_date', $from)->whereDateUpTo('assigned_date', $to)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', '!=', RiderCodGroup::MOVED_ON)->orWhereNotNull('earlier_amount'))
            ->get(['package_number', 'vendor_name', 'rider_name', 'rider_key', 'status', 'cod_group', 'cod_amount', 'assigned_date', 'earlier_amount', 'later_amount', 'amount_changed_at']);

        foreach ($parcels as $p) {
            $staffId = $who[$p->rider_key] ??= $matcher->staffIdFor($p->rider_name) ?? '';
            $key = self::key($staffId, $p->rider_key, $p->assigned_date->toDateString());
            $this->days[$key] ??= self::blank();

            if (($status = self::finalStatus($p)) !== null) {
                $this->days[$key]['parcels_total']++;
                $this->days[$key]['by_status'][$status]++;
            }
            if ($p->earlier_amount !== null) {
                $sentAt = $this->days[$key]['submitted']['at'] ?? null;
                $this->days[$key]['lowered'][] = [
                    'package_number' => $p->package_number,
                    'vendor_name' => $p->vendor_name,
                    'status' => $p->status,
                    'before' => (float) $p->earlier_amount,
                    'now' => (float) $p->later_amount,
                    // Paid in the DMS later: still counted here as the cash it was.
                    'missing' => round(max(0, (float) $p->earlier_amount - (float) $p->cod_amount), 2),
                    'seen_at' => $p->amount_changed_at?->toIso8601String(),
                    'after_submission' => $sentAt !== null && $p->amount_changed_at !== null
                        && $p->amount_changed_at->gte(CarbonImmutable::parse($sentAt)),
                ];
            }
        }
    }

    /** @return array{submitted: ?array<string, mixed>, parcels_total: int, by_status: array<string, int>, lowered: list<array<string, mixed>>} */
    public function of(?string $staffId, ?string $riderKey, string $date): array
    {
        return $this->days[self::key((string) $staffId, (string) $riderKey, $date)] ?? self::blank();
    }

    /** @return array{submitted: null, parcels_total: int, by_status: array<string, int>, lowered: array{}} */
    public static function blank(): array
    {
        return ['submitted' => null, 'parcels_total' => 0, 'by_status' => array_fill_keys(self::STATUSES, 0), 'lowered' => []];
    }

    /** The status a finished parcel is counted under, or null while it is still out or moved on. */
    private static function finalStatus(DmsRiderAssignment $p): ?string
    {
        $group = $p->cod_group ?? RiderCodGroup::CASH;
        if ($group === RiderCodGroup::PREPAID) {
            $is = RiderCodGroup::forStatus($p->status);

            return match (true) {
                $is === RiderCodGroup::CANCELLED => RiderCodGroup::CANCELLED,
                $is === null, in_array($is, RiderCodGroup::OPEN_GROUPS, true) => null,
                default => RiderCodGroup::PREPAID,
            };
        }

        return match (true) {
            $group === RiderCodGroup::CASH => 'delivered',
            in_array($group, RiderCodGroup::DAY_GROUPS, true) => $group,
            default => null,
        };
    }

    private static function key(string $staffId, string $riderKey, string $date): string
    {
        return ($staffId !== '' ? "staff:{$staffId}" : "name:{$riderKey}").'|'.$date;
    }
}
