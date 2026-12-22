<?php

namespace App\Services\Dms;

use App\Models\DmsPackage;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
    ) {}

    /**
     * @return array{assignments: int, reassigned: int, packages_filled: int, settlements: int, dates: string[]}
     */
    public function sync(DmsSyncConfig $config, string $from, string $to, ?string $syncLogId = null): array
    {
        $records = $this->fetch($config, $from, $to);

        $result = DB::transaction(fn () => $this->store($config, $records, $syncLogId));

        // Every day in the range, not only days with rows: a rider whose
        // parcels vanished from a re-fetch must have their day rebuilt to zero.
        $dates = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $settled = 0;
        foreach ($dates as $date) {
            $settled += $this->settlements->rebuild($config, $date);
        }

        return $result + ['settlements' => $settled, 'dates' => $dates];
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
     * @return array{assignments: int, reassigned: int, packages_filled: int}
     */
    private function store(DmsSyncConfig $config, array $records, ?string $syncLogId): array
    {
        $matcher = RiderStaffMatcher::forCompany($config->company_id);

        $stored = 0;
        $reassigned = 0;
        $filled = 0;
        $now = now();

        foreach ($records as $record) {
            $riderName = trim((string) $record->riderName);
            $key = self::riderKey($riderName);
            $delivered = $record->isDelivered();

            $existing = DmsRiderAssignment::where('company_id', $config->company_id)
                ->where('package_number', $record->packageNumber)
                ->first();

            $previous = $existing?->previous_rider_name;
            if ($existing && $existing->rider_key !== $key) {
                $previous = $existing->rider_name;
                $reassigned++;
            }

            DmsRiderAssignment::updateOrCreate(
                [
                    'company_id' => $config->company_id,
                    'package_number' => $record->packageNumber,
                ],
                [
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
                    'delivery_date' => $record->deliveryDate,
                    'assigned_date' => $record->deliveryDate ?? $record->createdDate,
                    'is_delivered' => $delivered,
                    'raw' => $record->raw,
                    'first_seen_at' => $existing?->first_seen_at ?? $now,
                    'last_seen_at' => $now,
                ],
            );
            $stored++;

            // The package sync stores parcels from a report with no rider
            // column. Fill the rider in, and the delivery date when that report
            // left it blank, but never overwrite one it did carry.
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

        return ['assignments' => $stored, 'reassigned' => $reassigned, 'packages_filled' => $filled];
    }

    /** One spelling per rider: lower case, single spaces. */
    public static function riderKey(?string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }
}
