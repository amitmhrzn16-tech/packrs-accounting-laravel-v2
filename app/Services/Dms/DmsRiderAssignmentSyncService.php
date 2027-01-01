<?php

namespace App\Services\Dms;

use App\Models\DmsPackage;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Brings the DMS's rider assignments into the accounting app.
 *
 *   fetch the parcels with a rider against them (Deliveries report)
 *   →  store one row per parcel in `dms_rider_assignments`
 *   →  fill the rider onto the stored `dms_packages` row that lacks one
 *   →  rebuild each rider's day in {@see RiderSettlementService}
 *
 * Re-running a range is safe. Assignments are keyed on the package number, so
 * a parcel seen again updates in place; settlements are keyed on rider and day,
 * and their journal entries follow the rules in RiderSettlementService: a draft
 * is redrafted, a posted entry is never touched.
 */
class DmsRiderAssignmentSyncService
{
    public function __construct(
        private readonly DmsClientFactory $clients,
        private readonly RiderSettlementService $settlements,
        private readonly PrepaidRiderParcels $prepaid,
    ) {}

    /**
     * @param  bool  $withOpen  read the parcels still out as well. They are read as they stand now and not
     *                          by day, so a past day read again can leave them to the hourly run.
     * @return array{assignments: int, reassigned: int, packages_filled: int, taken_back: int, settlements: int, dates: string[], open_parcels: ?int, open_error: ?string}
     */
    public function sync(DmsSyncConfig $config, string $from, string $to, ?string $syncLogId = null, bool $withOpen = true): array
    {
        $records = $this->fetch($config, $from, $to);

        $result = DB::transaction(fn () => $this->store($config, $records, $syncLogId));
        $rebuild = $result['rebuild'];
        unset($result['rebuild']);

        // The parcels still with a rider as Ready to Deliver, Postponed, Call
        // Not Received or Location Change, read as they stand now. A failure
        // here is reported and leaves the day's cash count as it is.
        $open = null;
        $openError = null;
        $client = $this->clients->for($config);
        if ($withOpen && $client instanceof DmsRiderOpenParcelsClient) {
            try {
                $openRecords = $client->fetchRiderOpenParcels($config);
                $stored = DB::transaction(fn () => $this->store($config, $openRecords, $syncLogId, true));
                $open = $stored['assignments'];
                $result['taken_back'] += $stored['taken_back'];
                $rebuild = array_merge($rebuild, $stored['rebuild']);
            } catch (\Throwable $e) {
                $openError = $e->getMessage();
            }
        }

        $this->storePrepaid($config, $client, $from, $to, $syncLogId);

        // Every day in the range, not only days with rows: a rider whose
        // parcels vanished from a re-fetch must have their day rebuilt to zero.
        // And any earlier day a parcel was counted on before it was taken
        // back, so that day stops counting it.
        $dates = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $settled = 0;
        foreach (array_values(array_unique(array_merge($dates, $rebuild))) as $date) {
            $settled += $this->settlements->rebuild($config, $date);
        }

        return $result + ['settlements' => $settled, 'dates' => $dates, 'open_parcels' => $open, 'open_error' => $openError];
    }

    /**
     * One rider's day read again, on their own request: their delivered COD
     * and prepaid parcels only, a handful of searches instead of everybody's.
     */
    public function syncRider(DmsSyncConfig $config, string $staffId, string $date): void
    {
        $client = $this->clients->for($config);
        if (! $client instanceof DmsRiderDayClient) {
            throw new RuntimeException('This DMS connection cannot read one rider at a time.');
        }

        $matcher = RiderStaffMatcher::forCompany($config->company_id);
        $day = $client->fetchRiderDay($config, $date, fn (string $name) => $matcher->staffIdFor($name) === $staffId);

        $stored = DB::transaction(fn () => $this->store($config, $day['cod'], null));
        $this->prepaid->store($config->company_id, $day['prepaid']);

        foreach (array_unique([$date, ...$stored['rebuild']]) as $changed) {
            $this->settlements->rebuild($config, $changed);
        }
    }

    /**
     * What riders carry that was paid for in advance. Only for riders with a
     * parcel in the last two weeks, one search each, and never in the way of
     * the cash: a failure is logged and the next hour tries again.
     */
    private function storePrepaid(DmsSyncConfig $config, object $client, string $from, string $to, ?string $syncLogId): void
    {
        if (! $client instanceof DmsRiderDayClient) {
            return;
        }

        $active = DmsRiderAssignment::where('company_id', $config->company_id)
            ->whereDateFrom('assigned_date', CarbonImmutable::parse($from)->subDays(14)->toDateString())
            ->distinct()->pluck('rider_key')->flip();

        try {
            for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
                $this->prepaid->store($config->company_id, $client->fetchRiderPrepaid(
                    $config, $d->toDateString(), fn (string $name) => $active->has(self::riderKey($name)),
                ), $syncLogId);
            }
        } catch (\Throwable $e) {
            Log::warning('Prepaid rider parcels were not read', ['company' => $config->company_id, 'error' => $e->getMessage()]);
        }
    }

    /** @return DmsPackageRecord[] */
    private function fetch(DmsSyncConfig $config, string $from, string $to): array
    {
        $client = $this->clients->for($config);

        if ($client instanceof DmsRiderAssignmentClient) {
            return $client->fetchRiderAssignments($config, $from, $to);
        }

        // A JSON driver names the rider on the package itself.
        if ($client instanceof DmsVendorClient) {
            return array_values(array_filter(
                $client->fetchPackages($config, $from, $to),
                fn (DmsPackageRecord $r) => filled($r->riderName),
            ));
        }

        throw new RuntimeException(
            'This DMS connection cannot list parcels, so it cannot say which rider has which parcel.'
        );
    }

    /**
     * @param  DmsPackageRecord[]  $records
     * @param  bool  $openList  the records are every open parcel there is now;
     *                          an open parcel not among them has moved on
     * @return array{assignments: int, reassigned: int, packages_filled: int, taken_back: int, rebuild: string[]}
     */
    private function store(DmsSyncConfig $config, array $records, ?string $syncLogId, bool $openList = false): array
    {
        $matcher = RiderStaffMatcher::forCompany($config->company_id);

        $stored = 0;
        $reassigned = 0;
        $filled = 0;
        $takenBack = 0;
        $rebuild = [];
        $seen = [];
        $now = now();

        foreach ($records as $record) {
            $riderName = trim((string) $record->riderName);
            $key = self::riderKey($riderName);
            $group = RiderCodGroup::forStatus($record->status);
            // Only the rider's cash counts as delivered. A Cancelled or Online
            // Pay parcel carries the day's delivery date too, and no cash.
            $delivered = $group === RiderCodGroup::CASH && $record->isDelivered();

            $existing = DmsRiderAssignment::where('company_id', $config->company_id)
                ->where('package_number', $record->packageNumber)
                ->first();

            $previous = $existing?->previous_rider_name;
            if ($existing && $existing->rider_key !== $key) {
                $previous = $existing->rider_name;
                $reassigned++;
            }

            // Counted as delivered before, and somebody has since moved it
            // back: not counted any more, and listed on the day it was.
            $wasCash = $existing && $existing->is_delivered
                && in_array($existing->cod_group, [null, RiderCodGroup::CASH], true);
            $takenBackOn = $existing?->taken_back_on?->toDateString();
            if ($wasCash && ! $delivered) {
                $takenBackOn = ($existing->delivery_date ?? $existing->assigned_date)?->toDateString();
                $takenBack++;
            } elseif ($delivered) {
                $takenBackOn = null;
            }
            if ($existing?->assigned_date && ($wasCash || $existing->taken_back_on) && ! $delivered) {
                $rebuild[] = $existing->assigned_date->toDateString();
            }

            // An open parcel has no delivery day: it sits on the day the DMS
            // last changed it (the day it was put into that status), so a
            // date's page shows that date's parcels only.
            $assigned = $record->deliveryDate
                ?? $record->statusDate
                ?? $takenBackOn
                ?? $existing?->assigned_date?->toDateString()
                ?? $record->createdDate;

            $lowered = $this->lowered($config, $record, $existing, $wasCash);

            DmsRiderAssignment::updateOrCreate(
                [
                    'company_id' => $config->company_id,
                    'package_number' => $record->packageNumber,
                ],
                $lowered + [
                    'sync_log_id' => $syncLogId,
                    'rider_name' => $riderName,
                    'rider_key' => $key,
                    'staff_id' => $matcher->staffIdFor($riderName),
                    'previous_rider_name' => $previous,
                    'vendor_name' => $record->vendorName,
                    // Kept as the DMS gives them, and only overwritten by a
                    // value: a later read that left a cell blank keeps the old.
                    'customer_name' => $record->customerName ?? $existing?->customer_name,
                    'customer_phone' => $record->customerPhone ?? $existing?->customer_phone,
                    'customer_address' => $record->customerAddress ?? $existing?->customer_address,
                    'package_type' => $record->packageType ?? $existing?->package_type,
                    'branch' => $record->branch,
                    'status' => $record->statusText() !== '' ? $record->statusText() : null,
                    'cod_amount' => $record->codAmount,
                    'created_date' => $record->createdDate,
                    'delivery_date' => $record->deliveryDate ?? $existing?->delivery_date?->toDateString(),
                    'assigned_date' => $assigned,
                    'is_delivered' => $delivered,
                    'cod_group' => $group,
                    'taken_back_on' => $takenBackOn,
                    'raw' => $record->raw,
                    'first_seen_at' => $existing?->first_seen_at ?? $now,
                    'last_seen_at' => $now,
                ],
            );
            $stored++;
            $seen[] = $record->packageNumber;

            // The package sync stores parcels from a report with no rider
            // column. Fill the rider in, and the delivery date when that report
            // left it blank, but never overwrite one it did carry. Only for
            // the rider's cash: an open parcel has not been delivered.
            if ($group !== RiderCodGroup::CASH) {
                continue;
            }

            $package = DmsPackage::where('company_id', $config->company_id)
                ->where('package_number', $record->packageNumber)
                ->first();

            if ($package && (blank($package->rider_name) || ($package->delivery_date === null && $record->deliveryDate))) {
                $package->forceFill([
                    'rider_name' => $package->rider_name ?: $riderName,
                    'delivery_date' => $package->delivery_date ?? $record->deliveryDate,
                ])->save();
                $filled++;
            }
        }

        // Every open parcel the DMS has now was in this list, so one that
        // was open and is not any more has had its status changed: it leaves
        // the page. Delivered, it comes back as cash with its day's fetch.
        if ($openList) {
            DmsRiderAssignment::where('company_id', $config->company_id)
                ->whereIn('cod_group', RiderCodGroup::OPEN_GROUPS)
                ->when($seen !== [], fn ($q) => $q->whereNotIn('package_number', $seen))
                ->update(['cod_group' => RiderCodGroup::MOVED_ON]);
        }

        return [
            'assignments' => $stored,
            'reassigned' => $reassigned,
            'packages_filled' => $filled,
            'taken_back' => $takenBack,
            'rebuild' => array_values(array_unique($rebuild)),
        ];
    }

    /**
     * An amount the DMS has lowered since the parcel counted as the rider's
     * cash, often to 0. The new amount is stored as always; the one before it
     * is kept beside it, so Rider COD Check can show the day to be looked at
     * again. An amount put back clears it.
     *
     * A parcel met here for the first time is compared with the package sync's
     * own copy, which may have been read while the amount was still there.
     *
     * @return array{earlier_amount: ?float, later_amount: ?float, amount_changed_at: mixed}
     */
    private function lowered(DmsSyncConfig $config, DmsPackageRecord $record, ?DmsRiderAssignment $existing, bool $wasCash): array
    {
        $before = match (true) {
            $existing?->earlier_amount !== null => (float) $existing->earlier_amount,
            (bool) $wasCash => (float) $existing->cod_amount,
            $existing === null && $record->isDelivered() => (float) DmsPackage::where('company_id', $config->company_id)
                ->where('package_number', $record->packageNumber)->whereNotNull('delivery_date')->value('cod_amount'),
            default => 0.0,
        };
        $now = (float) $record->codAmount;
        if ($now >= $before - 0.005) {
            return ['earlier_amount' => null, 'later_amount' => null, 'amount_changed_at' => null];
        }

        return [
            'earlier_amount' => $before,
            'later_amount' => $now,
            'amount_changed_at' => $existing?->later_amount !== null && abs((float) $existing->later_amount - $now) < 0.005
                ? $existing->amount_changed_at : now(),
        ];
    }

    /** One spelling per rider: lower case, single spaces. */
    public static function riderKey(?string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }
}
