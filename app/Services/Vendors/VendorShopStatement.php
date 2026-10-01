<?php

namespace App\Services\Vendors;

use App\Models\CodCashout;
use App\Models\DmsPackage;

/**
 * A completed COD cashout, shaped the way a vendor's shop reads a settlement.
 *
 * Extracted so the pull endpoint and the `settled` webhook produce the identical
 * document. The shop's settlement handler fetches the statement by reference and
 * falls back to the webhook body when that call fails — if the two shapes drifted
 * apart, that fallback would post a different set of numbers than the retry, and
 * the discrepancy would only ever show up during an outage.
 */
class VendorShopStatement
{
    /**
     * @return array<string, mixed>
     */
    public function for(CodCashout $cashout, string $companyId): array
    {
        $date = $cashout->date?->toDateString();

        // `adjustment` below is reported separately, and the shop's importer
        // subtracts BOTH — gross - fees - adjustment - net has to come to zero
        // or it flags the statement and refuses to post it. So the two must be
        // disjoint: everything the courier kept, except the declared
        // adjustment, which is named on its own.
        $charges = (float) $cashout->commission
            + (float) $cashout->inside_valley_charges
            + (float) $cashout->outside_valley_charges
            + (float) $cashout->banking_charges
            + (float) $cashout->cancellation_charges;

        $lines = DmsPackage::where('company_id', $companyId)
            ->delivered()
            ->whereRaw('LOWER(vendor_name) = ?', [mb_strtolower(trim((string) $cashout->vendor_name))])
            ->when($date, fn ($q) => $q->whereDateOn('delivery_date', $date))
            ->orderBy('package_number')
            ->get();

        return [
            'reference' => $cashout->reference_no ?: $cashout->id,
            'statement_id' => $cashout->reference_no ?: $cashout->id,
            // The document number a vendor quotes when querying a payment.
            // Sequential per company and stable, unlike the free-text reference.
            'invoice_no' => $cashout->invoice_no,
            'invoice_number' => $cashout->invoice_no,
            'date' => $date,
            'timestamp' => $cashout->date?->toIso8601String(),
            'vendor_name' => $cashout->vendor_name,

            'gross_amount' => round((float) $cashout->collection_amount, 2),
            // Commission and the delivery/banking/cancellation charges. NOT the
            // adjustment — see above.
            'total_charge' => round($charges, 2),
            // Only what we declared as an adjustment. Deriving it from the gap
            // would make every statement self-explaining, including a short
            // payment — which is the one thing worth stopping on.
            'adjustment' => round((float) $cashout->additional_charges, 2),
            'net_amount' => round((float) $cashout->total_cod_payment ?: (float) $cashout->cashout_amount, 2),

            'payment_method' => $cashout->payment_method,
            'status' => $cashout->status,

            'items' => $lines->map(fn (DmsPackage $p) => [
                'package_id' => $p->package_number,
                'package_number' => $p->package_number,
                // The shop's own order number, so its importer can join this
                // line back to the order that raised it.
                'ref_id' => $p->order_ref,
                'order_serial_no' => $p->order_ref,
                'package_amount' => round((float) $p->cod_amount, 2),
                'delivery_charge' => round((float) $p->delivery_charge, 2),
                'status' => $p->status,
                'delivered_date' => $p->delivery_date?->toDateString(),
                'customer_name' => $p->customer_name,
            ])->all(),
        ];
    }
}
