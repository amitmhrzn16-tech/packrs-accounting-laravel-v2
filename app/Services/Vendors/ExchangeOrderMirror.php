<?php

namespace App\Services\Vendors;

use App\Models\Attachment;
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
            $copy = ExchangeOrder::withoutGlobalScopes()->updateOrCreate(
                [
                    'company_id' => $vendor->portal_company_id,
                    'code' => $order->code,
                ],
                [
                    // `staff_id` points at the courier's staff table and that
                    // person is not the shop's employee, so the link stays
                    // empty — but the name travels in its own column. Buried in
                    // the notes it read as "Logged by —", hiding the one fact
                    // the vendor wants: who collected their goods.
                    'staff_id' => null,
                    'rider_name' => $order->staff?->name ?? $order->rider_name,
                    'customer_name' => $order->customer_name,
                    'customer_phone' => $order->customer_phone,
                    'customer_address' => $order->customer_address,
                    'vendor_name' => $order->company?->name ?? 'Courier',
                    'notes' => trim(implode(' · ', array_filter([
                        $order->notes,
                        'Verified by courier',
                    ]))),
                    'status' => $order->status,
                    'review_comment' => $order->review_comment,
                    'verified_at' => $order->verified_at,
                    // Verified after the photo was cleaned up: the shop is told
                    // it is gone, rather than that there never was one.
                    'photos_deleted_at' => $order->photos_deleted_at,
                ],
            );

            $this->copyAttachments($order, $copy);

            return $copy;
        } finally {
            self::$mirroring = false;
        }
    }

    /**
     * Give the vendor's copy the rider's photographs.
     *
     * The photo is the evidence — it is what the courier checked before
     * verifying, and the vendor is being told their goods came back. Without it
     * they get an assertion and no proof, which is the one thing likely to
     * start an argument.
     *
     * The rows point at the same stored file rather than duplicating it: same
     * disk, same path, re-keyed to the portal's company and its copy of the
     * order. Downloads are signed URLs issued to whoever can list the
     * attachment, so owning the row is what grants access — no file is moved
     * and nothing else becomes reachable.
     */
    private function copyAttachments(ExchangeOrder $order, ExchangeOrder $copy): void
    {
        $source = Attachment::withoutGlobalScopes()
            ->where('entity_type', 'exchange_orders')
            ->where('entity_id', $order->id)
            ->get();

        if ($source->isEmpty()) {
            return;
        }

        foreach ($source as $file) {
            Attachment::withoutGlobalScopes()->updateOrCreate(
                [
                    'entity_type' => 'exchange_orders',
                    'entity_id' => $copy->id,
                    'company_id' => $copy->company_id,
                    // Matched on the stored path so re-mirroring updates the
                    // same row instead of stacking a copy per sync.
                    'path' => $file->path,
                ],
                [
                    'url' => $file->url,
                    'disk' => $file->disk,
                    'file_name' => $file->file_name,
                    'file_size' => $file->file_size,
                    'file_type' => $file->file_type,
                    'content_hash' => $file->content_hash,
                    // The uploader was the courier's rider, who has no identity
                    // in the vendor's install; the name is on the order itself.
                    'created_by_id' => null,
                    'created_by_staff_id' => null,
                ],
            );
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
            $orders = ExchangeOrder::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('code', $code)
                ->get();

            foreach ($orders as $order) {
                // Only the copied rows go. The file itself is the courier's and
                // is still referenced by their own attachment record.
                Attachment::withoutGlobalScopes()
                    ->where('entity_type', 'exchange_orders')
                    ->where('entity_id', $order->id)
                    ->where('company_id', $companyId)
                    ->delete();

                $order->delete();
            }
        } finally {
            self::$mirroring = false;
        }
    }
}
