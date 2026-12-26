<?php

namespace App\Services\Vendors;

use App\Models\DmsParcelStatus;
use App\Models\NcmOrder;
use App\Models\TrackedParcel;
use App\Models\VendorParcel;
use App\Services\Dms\Tracking\ParcelStep;

/**
 * A few parcels by number, from what accounting keeps already: the hourly
 * reading of the DMS, the evening count and NCM's orders. Asks nobody anything.
 */
final class ParcelsForSupport
{
    public const MOST = 20;

    /**
     * @param  list<string>  $numbers
     * @return list<array<string, mixed>>
     */
    public function find(string $companyId, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }
        $of = fn (string $model) => $model::where('company_id', $companyId)->whereIn('package_number', $numbers)->get()->keyBy('package_number');
        [$tracked, $counted, $followed] = [$of(TrackedParcel::class), $of(VendorParcel::class), $of(DmsParcelStatus::class)];
        $ncm = NcmOrder::where('company_id', $companyId)->whereIn('vendor_order_ref', $numbers)->orderBy('created_at')
            ->get(['vendor_order_ref', 'destination_branch', 'ncm_status'])
            ->reject(fn (NcmOrder $o) => preg_match('/cancel|return stopped/i', (string) $o->ncm_status))->keyBy('vendor_order_ref');

        $found = [];
        foreach ($numbers as $n) {
            [$t, $c, $f, $o] = [$tracked->get($n), $counted->get($n), $followed->get($n), $ncm->get($n)];
            if ($t === null && $c === null && $f === null) {
                continue;
            }
            [$words, $on] = ParcelStep::ncmWords($o?->ncm_status);
            $found[] = [
                'number' => $n,
                'shop' => $t?->shop ?? $f?->vendor_name,
                'status' => $t ? ParcelStep::words($t->status) : ($f?->status ?? $c?->status),
                // When it came to that status, as far as anybody saw.
                'since' => ($t ? $t->since : $c?->since)?->format('Y-m-d'),
                'booked_on' => ($t?->booked_on ?? $f?->created_date)?->format('Y-m-d'),
                // Null when it was never read: that is not the same as nothing to collect.
                'cod' => $f?->amount ?? $c?->cod,
                'ncm_branch' => filled($o?->destination_branch) ? trim($o->destination_branch) : null,
                'ncm_status' => $words,
                'ncm_on' => $on,
            ];
        }

        return $found;
    }
}
