<?php

namespace App\Services\Dms;

use App\Models\DmsRiderAssignment;

/**
 * Stores the parcels riders carry that were paid for in advance.
 *
 * Beside the COD ones, in a group of their own, so a rider's list and parcel
 * count are whole while nothing that adds up cash ever sees them.
 */
class PrepaidRiderParcels
{
    /** Office paperwork after delivery. It changes the parcel's day in the DMS, not when it went out. */
    private const PAPERWORK = ['verified', 'invoiced'];

    /** @param DmsPackageRecord[] $records each with its rider and the day it was changed */
    public function store(string $companyId, array $records, ?string $syncLogId = null): int
    {
        if ($records === []) {
            return 0;
        }

        $matcher = RiderStaffMatcher::forCompany($companyId);
        $known = DmsRiderAssignment::where('company_id', $companyId)
            ->whereIn('package_number', array_map(fn ($r) => $r->packageNumber, $records))
            ->get()->keyBy('package_number');
        $stored = 0;

        foreach ($records as $r) {
            $was = $known->get($r->packageNumber);
            $group = RiderCodGroup::forStatus($r->status);
            $paperwork = in_array(mb_strtolower($r->statusText()), self::PAPERWORK, true);

            // Cash already counted stays as the COD read left it, and a parcel
            // first met as paperwork went out on a day nobody can say now.
            if (($was && in_array($was->cod_group, [null, RiderCodGroup::CASH], true))
                || (! $was && ($group === null || $paperwork))) {
                // Counted as cash, and the DMS now has it as paid already, with
                // no cash to collect. The count stays, and somebody should look.
                if ($was && $was->later_amount === null && (float) $was->cod_amount > 0) {
                    $was->update(['earlier_amount' => $was->cod_amount, 'later_amount' => 0, 'amount_changed_at' => now()]);
                }

                continue;
            }

            DmsRiderAssignment::updateOrCreate(
                ['company_id' => $companyId, 'package_number' => $r->packageNumber],
                [
                    'sync_log_id' => $syncLogId ?? $was?->sync_log_id,
                    'rider_name' => trim((string) $r->riderName),
                    'rider_key' => DmsRiderAssignmentSyncService::riderKey($r->riderName),
                    'staff_id' => $matcher->staffIdFor($r->riderName),
                    'vendor_name' => $r->vendorName,
                    'customer_name' => $r->customerName ?? $was?->customer_name,
                    'customer_phone' => $r->customerPhone ?? $was?->customer_phone,
                    'customer_address' => $r->customerAddress ?? $was?->customer_address,
                    'package_type' => $r->packageType ?? $was?->package_type,
                    'branch' => $r->branch,
                    'status' => $r->statusText() !== '' ? $r->statusText() : null,
                    'cod_amount' => 0,
                    'created_date' => $r->createdDate,
                    'assigned_date' => $paperwork ? $was->assigned_date : $r->statusDate,
                    'is_delivered' => false,
                    // Any other status means it is not with the rider any more.
                    'cod_group' => $group === null ? RiderCodGroup::MOVED_ON : RiderCodGroup::PREPAID,
                    'first_seen_at' => $was?->first_seen_at ?? now(),
                    'last_seen_at' => now(),
                ],
            );
            $stored++;
        }

        return $stored;
    }
}
