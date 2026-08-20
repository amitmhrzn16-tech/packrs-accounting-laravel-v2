<?php

namespace App\Services\Vendors;

use App\Models\CodCashout;
use App\Models\DmsSyncConfig;
use App\Models\Transaction;
use App\Models\Vendor;

/**
 * Reflects a courier's completed COD cashout into the vendor's own books.
 *
 * Without this the two sides drift apart and both are right: the courier
 * records paying 15,000 out, the vendor never records receiving it, and the
 * vendor's receivable grows forever. They are separate companies with separate
 * ledgers, so somebody has to carry the entry across.
 *
 * ─── WHOSE DECISION THIS IS ─────────────────────────────────────────────────
 * The vendor chooses how it lands, via `cashout_sync_mode` on its own DMS
 * config — not the courier's:
 *
 *   pending       a pending money-in transaction the vendor reviews (default)
 *   auto_approve  posted approved, no review
 *   notify        nothing is written; the vendor enters it themselves
 *
 * The default is `pending` because one company writing approved entries into
 * another company's books should be something you switch on deliberately.
 * ────────────────────────────────────────────────────────────────────────────
 */
class CashoutMirror
{
    public const MODE_PENDING = 'pending';

    public const MODE_AUTO_APPROVE = 'auto_approve';

    public const MODE_NOTIFY = 'notify';

    public const MODES = [self::MODE_PENDING, self::MODE_AUTO_APPROVE, self::MODE_NOTIFY];

    /**
     * Guards against a mirror mirroring itself.
     *
     * Writing the vendor's copy fires the same observer that called us. If that
     * company happened to have a vendor record pointing back at the courier,
     * the two would settle each other forever.
     */
    private static bool $mirroring = false;

    /**
     * Mirror a cashout, or withdraw the mirror if it is no longer completed.
     *
     * Returns the vendor-side transaction when one was written, null otherwise
     * (no portal, notify-only, or the cashout isn't settled).
     */
    public function reflect(CodCashout $cashout): ?Transaction
    {
        if (self::$mirroring) {
            return null;
        }

        $portal = $this->portalFor($cashout);

        if (! $portal) {
            return null;
        }

        [$company, $mode] = $portal;
        $reference = "courier_cashout:{$cashout->id}";

        // Cancelled means the settlement is off the table entirely — the copy
        // and any receipt go with it.
        if ($cashout->status === 'cancelled') {
            $this->withdraw($company->id, $reference);

            return null;
        }

        // A draft is still worth showing: the vendor wants to see what is queued
        // to be paid, not only what has been. It is copied with its own status,
        // so nothing reads as settled that isn't.
        $this->mirrorCashout($cashout, $company->id);

        // Only settled money becomes a receipt in the books. A draft is a plan.
        if ($cashout->status !== 'completed' || $mode === self::MODE_NOTIFY) {
            $this->withdrawTransaction($company->id, $reference);

            return null;
        }

        // ─── DOUBLE-COUNTING GUARD ──────────────────────────────────────────
        // A vendor-side company that posts its own COD sales has ALREADY booked
        // this money as revenue, on the day the parcel was delivered. The
        // courier handing it over is not a second sale — it is the receivable
        // from that sale being settled, which moves nothing through the P&L.
        //
        // The legacy transactions table has only income and expense, so there
        // is no honest way to record a balance-sheet movement here. Recording
        // nothing is right; recording income would state the shop's revenue at
        // roughly twice what it earned.
        //
        // The cashout copy above still shows the vendor the payment arrived.
        if ($this->alreadyBooksCodAsSales($company->id)) {
            $this->withdrawTransaction($company->id, $reference);

            return null;
        }

        $amount = (float) $cashout->total_cod_payment ?: (float) $cashout->cashout_amount;

        if (abs($amount) < 0.01) {
            $this->withdraw($company->id, $reference);

            return null;
        }

        $existing = Transaction::where('company_id', $company->id)
            ->where('reference_no', $reference)
            ->first();

        // Once the vendor has approved the receipt it is theirs; the courier
        // editing its own record must not silently rewrite the vendor's books.
        if ($existing && $existing->status === 'approved' && $mode !== self::MODE_AUTO_APPROVE) {
            return $existing;
        }

        return Transaction::updateOrCreate(
            ['company_id' => $company->id, 'reference_no' => $reference],
            [
                // Money in: the courier has paid over the COD it was holding.
                // Not sales — the sale was posted when the parcel was delivered.
                // This settles the receivable that sale created.
                'type' => 'income',
                'amount' => round(abs($amount), 2),
                'category_id' => null,
                'particulars' => "COD received from courier · {$cashout->vendor_name}"
                    .($cashout->reference_no ? " · {$cashout->reference_no}" : ''),
                'date' => $cashout->date,
                'payment_method' => $cashout->payment_method ?: 'bank',
                'created_by_id' => $company->created_by_id,
                'source' => 'courier_cashout',
                'status' => $mode === self::MODE_AUTO_APPROVE ? 'approved' : 'pending',
            ],
        );
    }

    /**
     * Copy the settlement itself into the vendor's books, so its COD Cashout
     * page shows what the courier actually collected, kept and paid — not just
     * the net figure that landed.
     *
     * Carries the courier's own document number in `reference_no`, which is how
     * a vendor querying a payment quotes it back. The vendor's copy gets its own
     * `invoice_no` from its own sequence, because it is that company's document.
     *
     * The copy is read-only in spirit: it is rewritten from the courier's row on
     * every save, so editing it on the vendor side would be undone. Any figure
     * the vendor disputes belongs in a conversation, not an edit.
     */
    private function mirrorCashout(CodCashout $cashout, string $companyId): void
    {
        $company = \App\Models\Company::find($companyId);

        if (! $company?->created_by_id) {
            return;
        }

        self::$mirroring = true;

        try {
            $this->writeMirror($cashout, $companyId, $company);
        } finally {
            self::$mirroring = false;
        }
    }

    private function writeMirror(CodCashout $cashout, string $companyId, \App\Models\Company $company): void
    {
        // The money columns are NOT NULL with defaults, so a figure the courier
        // never filled in is omitted rather than copied as null — the column
        // default is a better answer than a constraint violation.
        $figures = array_filter([
            'collection_amount' => $cashout->collection_amount,
            'commission' => $cashout->commission,
            'inside_valley_charges' => $cashout->inside_valley_charges,
            'outside_valley_charges' => $cashout->outside_valley_charges,
            'banking_charges' => $cashout->banking_charges,
            'cancellation_charges' => $cashout->cancellation_charges,
            'additional_charges' => $cashout->additional_charges,
            'additional_charges_label' => $cashout->additional_charges_label,
            'cashout_amount' => $cashout->cashout_amount,
            'total_cod_payment' => $cashout->total_cod_payment,
            'payment_method' => $cashout->payment_method,
        ], fn ($v) => $v !== null);

        \App\Models\CodCashout::updateOrCreate(
            [
                'company_id' => $companyId,
                'reference_no' => $cashout->invoice_no ?: "courier:{$cashout->id}",
            ],
            $figures + [
                // The courier is the counterparty on the vendor's copy.
                'vendor_name' => $cashout->company?->name ?? 'Courier',
                'date' => $cashout->date,
                // Carried across, not forced: a draft on our side must not look
                // settled on theirs.
                'status' => $cashout->status,
                'description' => ($cashout->status === 'completed' ? 'Settled by courier · ' : 'Awaiting payment · ')
                    .($cashout->invoice_no ?: $cashout->reference_no),
                'created_by' => $company->created_by_id,
            ],
        );
    }

    /**
     * Whether this company books COD as sales income when a parcel is
     * delivered — in which case the courier's later payment must not be booked
     * as income a second time.
     */
    private function alreadyBooksCodAsSales(string $companyId): bool
    {
        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        return $config
            && $config->post_transactions
            && $config->isVendorSide();
    }

    /**
     * Replay every cashout this vendor already has into its portal.
     *
     * The observer only fires on save, so a portal provisioned after the courier
     * has been settling for months starts empty — the vendor's whole history is
     * sitting one company away, invisible. Called when a portal is created, and
     * available as a command for portals created before this existed.
     *
     * @return int cashouts reflected
     */
    public function backfillFor(Vendor $vendor): int
    {
        if (! $vendor->portal_company_id) {
            return 0;
        }

        $count = 0;

        CodCashout::withoutGlobalScopes()
            ->where('company_id', $vendor->company_id)
            ->whereRaw('LOWER(vendor_name) = ?', [mb_strtolower(trim($vendor->name))])
            ->orderBy('date')
            ->chunkById(200, function ($cashouts) use (&$count) {
                foreach ($cashouts as $cashout) {
                    $this->reflect($cashout);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Take back the mirror for a cashout that no longer exists.
     *
     * Deletion can't go through `reflect` — the row still reads `completed` on
     * its way out, so reflecting it would helpfully re-create the very entry
     * that should be disappearing.
     */
    public function withdrawFor(CodCashout $cashout): void
    {
        if ($portal = $this->portalFor($cashout)) {
            $this->withdraw($portal[0]->id, "courier_cashout:{$cashout->id}");
        }
    }

    /**
     * The vendor's portal company and its chosen mode, or null when this
     * cashout has no vendor portal behind it.
     *
     * @return array{0: \App\Models\Company, 1: string}|null
     */
    private function portalFor(CodCashout $cashout): ?array
    {
        // `cod_cashouts.vendor_name` is free text, so the match is by name —
        // the same key the DMS ledger and the sync already agree on.
        $vendor = Vendor::where('company_id', $cashout->company_id)
            ->whereNotNull('portal_company_id')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $cashout->vendor_name))])
            ->with('portalCompany')
            ->first();

        if (! $vendor?->portalCompany) {
            return null;
        }

        $mode = DmsSyncConfig::where('company_id', $vendor->portal_company_id)
            ->value('cashout_sync_mode') ?: self::MODE_PENDING;

        return [$vendor->portalCompany, in_array($mode, self::MODES, true) ? $mode : self::MODE_PENDING];
    }

    /**
     * Remove the receipt only. Used when a settlement drops back to draft: the
     * money hasn't moved, but the vendor should still see the cashout queued.
     */
    private function withdrawTransaction(string $companyId, string $reference): void
    {
        // An approved receipt is the vendor's own record now; only an
        // unreviewed one is ours to take back.
        Transaction::where('company_id', $companyId)
            ->where('reference_no', $reference)
            ->where('status', 'pending')
            ->delete();
    }

    /** Remove both the receipt and the settlement copy. */
    private function withdraw(string $companyId, string $reference): void
    {
        $this->withdrawTransaction($companyId, $reference);

        // The settlement copy goes with it — it only ever described a payment
        // the courier has now unmade.
        $cashoutId = str_replace('courier_cashout:', '', $reference);
        $source = CodCashout::withoutGlobalScopes()->find($cashoutId);

        if ($source) {
            self::$mirroring = true;
            try {
                CodCashout::where('company_id', $companyId)
                    ->where('reference_no', $source->invoice_no ?: "courier:{$source->id}")
                    ->delete();
            } finally {
                self::$mirroring = false;
            }
        }
    }
}
