<?php

namespace App\Services\Vendors;

use App\Models\ExchangeOrder;
use App\Models\Vendor;

/**
 * Copies a courier's verified exchange orders into the vendor's own portal.
 *
 * An exchange is a courier record — a rider logged it, someone at the courier
 * checked it — but it is the vendor's goods that came back. Without a copy the
 * shop sees a delivery that simply never settled and has no way to explain it.
 *
 * ─── VERIFIED ONLY ──────────────────────────────────────────────────────────
 * Same rule as the shop API: an exchange is a rider's claim until somebody
 * checks it. Copying unverified ones would have a shop reversing sales on the
 * strength of a possible mistype. An exchange that later loses its verification
 * is withdrawn again.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The rider is carried as text, not a link: `staff_id` points at the courier's
 * staff table, and that person is not an employee of the shop.
 */
class ExchangeOrderMirror
{
    /** Guards against a mirrored row re-triggering the observer. */
    private static bool $mirroring = false;

    /**
     * Reflect one exchange order into the vendor's portal, or withdraw it.
     */
    public function reflect(ExchangeOrder $order): ?ExchangeOrder
    {
        if (self::$mirroring) {
            return null;
        }

        $vendor = $this->portalVendorFor($order);

        if (! $vendor?->portalCompany) {
            return null;
        }

        // An exchange that loses its verification is withdrawn again — the shop
        // should not keep reversing a sale on a claim we no longer stand behind.
        if ($order->verified_at === null) {
            $this->withdraw($vendor->portal_company_id, $order->code);

            return null;
        }

        self::$mirroring = true;

        try {
            return ExchangeOrder::withoutGlobalScopes()->updateOrCreate(
                [
                    'company_id' => $vendor->portal_company_id,
                    'code' => $order->code,
                ],
                [
                    // The courier's rider isn't the shop's employee, so the name
                    // travels in the notes and the link stays empty.
                    'staff_id' => null,
                    'customer_name' => $order->customer_name,
                    'customer_phone' => $order->customer_phone,
                    'customer_address' => $order->customer_address,
                    'vendor_name' => $order->company?->name ?? 'Courier',
                    'notes' => trim(implode(' · ', array_filter([
                        $order->notes,
                        $order->staff?->name ? 'Rider: '.$order->staff->name : null,
                        'Verified by courier',
                    ]))),
                    'status' => $order->status,
                    'review_comment' => $order->review_comment,
                    'verified_at' => $order->verified_at,
                ],
            );
        } finally {
            self::$mirroring = false;
        }
    }

    /**
     * Replay a vendor's verified exchange history into a freshly created portal.
     *
     * @return int orders reflected
     */
    public function backfillFor(Vendor $vendor): int
    {
        if (! $vendor->portal_company_id) {
            return 0;
        }

        $count = 0;

        ExchangeOrder::withoutGlobalScopes()
            ->where('company_id', $vendor->company_id)
            ->whereNotNull('verified_at')
            ->where(fn ($q) => $q
                ->where('vendor_id', $vendor->id)
                ->orWhereRaw('LOWER(vendor_name) = ?', [mb_strtolower(trim($vendor->name))]))
            ->with(['staff:id,name', 'company:id,name'])
            ->chunkById(200, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    if ($this->reflect($order)) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /** The vendor this exchange belongs to, if it has a portal. */
    private function portalVendorFor(ExchangeOrder $order): ?Vendor
    {
        return Vendor::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->whereNotNull('portal_company_id')
            ->where(fn ($q) => $q
                ->where('id', $order->vendor_id)
                ->orWhereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $order->vendor_name))]))
            ->with('portalCompany')
            ->first();
    }

    /** Remove the portal's copy of one exchange, matched on its code. */
    private function withdraw(string $companyId, string $code): void
    {
        self::$mirroring = true;

        try {
            ExchangeOrder::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('code', $code)
                ->delete();
        } finally {
            self::$mirroring = false;
        }
    }
}
