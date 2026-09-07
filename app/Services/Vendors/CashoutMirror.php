<?php

namespace App\Services\Vendors;

use App\Models\Attachment;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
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
     * The charge columns, as the vendor's own cost lines.
     *
     * Posted one leg each rather than a single lumped "delivery charges": the
     * P&L groups by category, so one bucket makes the whole courier cost a
     * single opaque number the vendor cannot question. Split, they can see they
     * paid more in banking charges than commission — which is the kind of thing
     * worth renegotiating.
     *
     * column => [category name in the vendor's books, reference suffix]
     */
    public const CHARGE_LINES = [
        'commission' => ['Courier Commission', 'commission'],
        'inside_valley_charges' => ['Inside Valley Delivery', 'inside_valley'],
        'outside_valley_charges' => ['Outside Valley Delivery', 'outside_valley'],
        'banking_charges' => ['Banking Charges', 'banking'],
        'cancellation_charges' => ['Cancellation Charges', 'cancellation'],
        'additional_charges' => ['Other Courier Charges', 'additional'],
    ];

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
        //
        // ─── THE CHARGES ARE NOT PART OF THAT ───────────────────────────────
        // Withdrawing the income here is right; withdrawing the charges with it
        // was not. What the courier kept is a fee the shop paid for delivery —
        // a real cost, on any reading, whether or not the shop books its own
        // sales. Taking it out left the shops with the best records showing no
        // delivery cost at all: their income came from their own sales, their
        // expenses never got the courier's bill, and their margin read as if
        // shipping were free.
        //
        // So the guard stops the SALE being counted twice, which is all it was
        // ever for, and the fee posts either way.
        $amount = (float) $cashout->total_cod_payment ?: (float) $cashout->cashout_amount;

        if ($this->alreadyBooksCodAsSales($company->id)) {
            $this->withdrawTransaction($company->id, $reference);

            $config = DmsSyncConfig::where('company_id', $company->id)->first();

            /*
             * The same charges the other path posts, by the same arithmetic.
             *
             * This read only the declared columns, so a settlement whose fee was
             * never itemised produced no expense here at all — while the path a
             * few lines down would have posted the gap between what was
             * collected and what was paid as an unitemised deduction.
             *
             * A shop that keeps its own sales is precisely the shop whose
             * courier charges appear nowhere else, and 25,000 collected against
             * 23,500 paid is 1,500 it was charged whether or not anybody typed
             * it into a commission field. Two readings of one settlement, and
             * the stricter one applied only to the books least able to spare it.
             */
            ['declared' => $declared, 'unitemised' => $unitemised, 'charges' => $charges]
                = $this->split($cashout, $amount);

            if ($charges > 0.01) {
                $this->postExpense($company, $cashout, $config, $declared, $unitemised, $reference, $mode);
            } else {
                $this->withdrawChargeLegs($company->id, $reference);
            }

            return null;
        }

        if (abs($amount) < 0.01) {
            $this->withdraw($company->id, $reference);

            return null;
        }

        $config = DmsSyncConfig::where('company_id', $company->id)->first();

        $existing = Transaction::where('company_id', $company->id)
            ->where('reference_no', $reference)
            ->first();

        // ─── AN APPROVED RECEIPT IS THEIRS; A MISSING EXPENSE IS NOT ────────
        // Once the vendor has approved the receipt it is theirs, and the
        // courier editing its own record must not silently rewrite the vendor's
        // books. That is about the income row, and this returned before the
        // charges were even worked out — so approving a receipt permanently
        // froze the charge legs too, including ones that had never been written.
        //
        // A vendor who verifies their receipts, which is the whole point of the
        // pending mode, was therefore the vendor least likely to see what the
        // courier charged them: every approval sealed off another settlement,
        // and any later replay skipped it. Creating an expense that never
        // existed rewrites nothing anybody approved.
        //
        // The legs themselves keep the same protection one level down —
        // `postExpense` leaves an approved leg alone — and withdrawal only ever
        // takes back rows still pending.
        $incomeIsTheirs = $existing && $existing->status === 'approved' && $mode !== self::MODE_AUTO_APPROVE;

        // ─── WHAT THE VENDOR ACTUALLY EARNED ────────────────────────────────
        // A single net figure hides the two facts the vendor's books need: the
        // COD is their sales income, and the courier's charges are their cost
        // of getting the goods there. Netting them states revenue at what was
        // left after somebody else's fee.
        //
        // So where the collection is known it lands as two entries — gross in,
        // whatever the courier kept out — which nets to the same money and
        // reads as a real P&L.
        //
        // ─── WHEN THE CHARGES AREN'T ITEMISED ───────────────────────────────
        // Requiring the charge columns to add up exactly left out the shape
        // most settlements actually take: a collection and a smaller payment,
        // with nothing filled in between. 25,000 collected and 23,500 paid is
        // 1,500 the courier kept, whether or not anybody typed it into a
        // commission field — and from the vendor's side that is unambiguously
        // money collected on their behalf that never arrived, which is a cost.
        // Refusing to post it left them with one netted figure and no way to
        // see what they were charged, which is the thing they asked to see.
        //
        // The label carries the difference: an itemised deduction is named as
        // delivery charges, an unexplained one says so, so a short payment
        // still reads as something to query rather than a fee they agreed to.
        //
        // A gap alongside charges that don't match it is the one case still
        // refused — two contradictory accounts of the same money, where any
        // split would state a number nobody claimed.
        // ─── ONE RULE, EVERY SHAPE ──────────────────────────────────────────
        // Earlier versions branched on whether the collection was recorded and
        // whether the declared charges reconciled with it, and refused to split
        // anything that did not. That refusal is what kept coming back as
        // "the charges aren't showing": a settlement whose figures disagree is
        // exactly the one a vendor most wants itemised, and refusing to post it
        // hid the disagreement instead of surfacing it.
        //
        // So nothing is refused now. The gross is whatever is largest of the
        // recorded collection and what the payment plus the declared charges
        // implies — the two ways of knowing what was collected, taking the one
        // that accounts for more money. Declared charges post as themselves;
        // anything still missing between gross and the payment posts as an
        // unitemised deduction, named so it reads as something to query.
        //
        // The invariant that matters holds in every case: income minus the
        // charge legs equals what actually arrived.
        ['gross' => $gross, 'declared' => $declared, 'unitemised' => $unitemised, 'charges' => $charges]
            = $this->split($cashout, $amount);

        $split = $charges > 0.01;

        if ($split) {
            $this->postExpense($company, $cashout, $config, $declared, max($unitemised, 0.0), $reference, $mode);
        } else {
            // A previous save may have split; don't leave the expense behind.
            $this->withdrawChargeLegs($company->id, $reference);
        }

        if ($incomeIsTheirs) {
            return $existing;
        }

        return Transaction::updateOrCreate(
            ['company_id' => $company->id, 'reference_no' => $reference],
            [
                'type' => 'income',
                'amount' => $split ? $gross : round(abs($amount), 2),
                // Where the vendor said this belongs. Null keeps the old
                // behaviour for a portal that has not chosen yet.
                'category_id' => $config?->cod_category_id,
                'particulars' => ($split ? 'COD sales collected by courier' : 'COD received from courier')
                    ." · {$cashout->vendor_name}"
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
        $company = Company::find($companyId);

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

    private function writeMirror(CodCashout $cashout, string $companyId, Company $company): void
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

        $copy = CodCashout::updateOrCreate(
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

        $this->copyAttachments($cashout, $copy);
    }

    /**
     * Give the vendor's copy the settlement's paperwork.
     *
     * Attachments are keyed on the row they were uploaded against, and the
     * vendor's copy is a different row in a different company — so the deposit
     * slip or signed statement proving the payment stayed on the courier's
     * side, visible only to the party who already knew.
     *
     * The rows point at the same stored file rather than duplicating it: same
     * disk, same path, re-keyed to the portal and its copy. Downloads are
     * signed URLs issued to whoever can list the attachment, so owning the row
     * is what grants access; no file moves and nothing else becomes reachable.
     */
    private function copyAttachments(CodCashout $cashout, CodCashout $copy): void
    {
        $source = Attachment::withoutGlobalScopes()
            ->where('entity_type', 'cod_cashouts')
            ->where('entity_id', $cashout->id)
            ->get();

        if ($source->isEmpty()) {
            return;
        }

        foreach ($source as $file) {
            Attachment::withoutGlobalScopes()->updateOrCreate(
                [
                    'entity_type' => 'cod_cashouts',
                    'entity_id' => $copy->id,
                    'company_id' => $copy->company_id,
                    // Matched on the stored path so re-mirroring updates the
                    // same row rather than stacking a copy per save.
                    'path' => $file->path,
                ],
                [
                    'url' => $file->url,
                    'disk' => $file->disk,
                    'file_name' => $file->file_name,
                    'file_size' => $file->file_size,
                    'file_type' => $file->file_type,
                    'content_hash' => $file->content_hash,
                    // Uploaded by the courier's staff, who have no identity in
                    // the vendor's install.
                    'created_by_id' => null,
                    'created_by_staff_id' => null,
                ],
            );
        }
    }

    /**
     * Why a cashout did or didn't reach the vendor's books.
     *
     * Every guard in reflect() returns null and writes nothing. That is right
     * for a save path — a settlement must not fail because a vendor has no
     * portal — but it means seven different reasons all look identical from the
     * outside: nothing happened, and nothing said why. Chasing "the income
     * isn't showing" then means reading this class instead of the screen.
     *
     * This runs the same checks in the same order and writes nothing, so the
     * app can answer the question instead of somebody guessing at it.
     *
     * @return array{mirrored: bool, reason: string, portal: ?string}
     */
    /**
     * How a settlement divides into what was collected and what was kept.
     *
     * Shared with {@see explain} deliberately. The two drifted apart — the
     * posting stopped refusing settlements whose figures disagree, and the
     * explanation went on reporting that refusal — so a vendor was told their
     * charges "cannot be split" while the split sat in their ledger. One
     * calculation cannot contradict itself.
     *
     * @return array{gross: float, declared: float, unitemised: float, charges: float}
     */
    private function split(CodCashout $cashout, float $amount): array
    {
        $declared = $this->chargesOn($cashout);
        $recorded = round((float) $cashout->collection_amount, 2);
        $net = abs($amount);

        // The two ways of knowing what was collected; take the one that
        // accounts for more money.
        $gross = round(max($recorded, $net + $declared), 2);
        $unitemised = round($gross - $net - $declared, 2);

        return [
            'gross' => $gross,
            'declared' => $declared,
            'unitemised' => max($unitemised, 0.0),
            'charges' => round($declared + max($unitemised, 0.0), 2),
        ];
    }

    public function explain(CodCashout $cashout): array
    {
        $vendor = Vendor::where('company_id', $cashout->company_id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $cashout->vendor_name))])
            ->first();

        if (! $vendor) {
            return [
                'mirrored' => false,
                'portal' => null,
                'reason' => "No vendor named \"{$cashout->vendor_name}\" — the cashout's vendor name has to match "
                    .'a vendor record exactly for its books to be found.',
            ];
        }

        if (! $vendor->portal_company_id) {
            return ['mirrored' => false, 'portal' => null, 'reason' => "{$vendor->name} has no portal."];
        }

        $company = $vendor->portalCompany()->first();

        if (! $company) {
            return ['mirrored' => false, 'portal' => null, 'reason' => 'The linked portal company is missing.'];
        }

        $portal = $company->name;
        $mode = DmsSyncConfig::where('company_id', $company->id)->value('cashout_sync_mode') ?: self::MODE_PENDING;

        if ($cashout->status === 'cancelled') {
            return ['mirrored' => false, 'portal' => $portal, 'reason' => 'Cancelled — nothing to record.'];
        }

        if ($cashout->status !== 'completed') {
            return [
                'mirrored' => false,
                'portal' => $portal,
                'reason' => "Status is \"{$cashout->status}\" — only a completed cashout posts to their books.",
            ];
        }

        if ($mode === self::MODE_NOTIFY) {
            return [
                'mirrored' => false,
                'portal' => $portal,
                'reason' => 'The vendor chose "notify only" — they enter it themselves.',
            ];
        }

        if ($this->alreadyBooksCodAsSales($company->id)) {
            return [
                'mirrored' => false,
                'portal' => $portal,
                'reason' => 'That portal has posted its own COD sales, so this payment settles a '
                    ."receivable rather than being income again. The courier's charges still post "
                    .'as its expense.',
            ];
        }

        $amount = (float) $cashout->total_cod_payment ?: (float) $cashout->cashout_amount;

        if (abs($amount) < 0.01) {
            return ['mirrored' => false, 'portal' => $portal, 'reason' => 'No amount was paid over.'];
        }

        ['gross' => $gross, 'declared' => $declared, 'unitemised' => $unitemised, 'charges' => $charges]
            = $this->split($cashout, $amount);

        /*
         * Income without an expense beside it is the thing people ask about,
         * and it has an innocent cause: nothing was kept.
         *
         * The charges are whatever the courier declared plus whatever is
         * missing between the collection and the payment. When a settlement
         * records no charge columns and pays over everything it collected,
         * both are nought — there is no cost to post, and the ledger showing
         * income alone is correct rather than broken. Saying so is the
         * difference between a vendor checking their paperwork and a vendor
         * reporting a bug.
         */
        if ($charges <= 0.01) {
            return [
                'mirrored' => true,
                'portal' => $portal,
                'reason' => $gross > abs($amount) + 0.01
                    ? 'Posted as income only. No charge columns are filled in.'
                    : sprintf(
                        'Posted as income only — no expense, because nothing was kept: %s collected, '
                        .'%s paid over, and no charges recorded.',
                        number_format($gross, 2), number_format(abs($amount), 2),
                    ),
            ];
        }

        if ($unitemised > 0.01) {
            return [
                'mirrored' => true,
                'portal' => $portal,
                'reason' => sprintf(
                    'Posted split: %s income, %s expense — of which %s is an unexplained deduction, '
                    .'the gap between what was collected and what was paid over.',
                    number_format($gross, 2), number_format($charges, 2), number_format($unitemised, 2),
                ),
            ];
        }

        return ['mirrored' => true, 'portal' => $portal, 'reason' => 'Posted.'];
    }

    /**
     * Take back every charge leg of one cashout.
     *
     * The legs are separate rows now, so the single `:charges` reference the
     * old shape used no longer finds them — and a stale leg left behind is an
     * expense in the vendor's books for money nobody kept.
     */
    private function withdrawChargeLegs(string $companyId, string $reference): void
    {
        $suffixes = array_column(self::CHARGE_LINES, 1);
        $suffixes[] = 'unitemised';

        foreach ($suffixes as $suffix) {
            $this->withdrawTransaction($companyId, "{$reference}:charges:{$suffix}");
        }

        // The pre-split shape, for books written before the legs existed.
        $this->withdrawTransaction($companyId, "{$reference}:charges");
    }

    /** Everything the courier kept out of the collection. */
    private function chargesOn(CodCashout $cashout): float
    {
        return round(
            (float) $cashout->commission
            + (float) $cashout->inside_valley_charges
            + (float) $cashout->outside_valley_charges
            + (float) $cashout->banking_charges
            + (float) $cashout->cancellation_charges
            + (float) $cashout->additional_charges,
            2,
        );
    }

    /**
     * The courier's charges, as the vendor's own cost lines.
     *
     * One entry per charge that is actually non-zero, each keyed on its own
     * reference so it updates in place, and each in its own category so the
     * P&L breaks the courier cost down instead of showing one opaque figure.
     *
     * When the charges were never itemised there is only the gap to post, and
     * it says so — a short payment must still read as something to query rather
     * than a fee the vendor agreed to.
     *
     * @return int legs written
     */
    private function postExpense(
        Company $company,
        CodCashout $cashout,
        ?DmsSyncConfig $config,
        float $declared,
        float $unitemised,
        string $reference,
        string $mode,
    ): int {
        $status = $mode === self::MODE_AUTO_APPROVE ? 'approved' : 'pending';
        $written = 0;

        // The vendor's chosen account is the fallback, not the override.
        //
        // Sending every leg to it would collapse the breakdown back into one
        // figure, which is the thing the split exists to prevent — a vendor
        // cannot see they pay more in banking charges than commission if both
        // land in "Courier charges". Each itemised kind gets its own category;
        // the chosen account catches the unitemised case, where there is
        // genuinely only one number to place.
        $fallback = $config?->charge_category_id;

        // Every declared charge as itself, plus whatever is left unaccounted
        // for. Both kinds coexist: a settlement can declare a commission and
        // still be short by an amount nobody has explained.
        $legs = $this->itemisedLegs($cashout);
        $legs['unitemised'] = ['Courier deduction (not itemised)', round($unitemised, 2)];

        foreach ($legs as $suffix => [$label, $amount]) {
            if ($amount < 0.01) {
                $this->withdrawTransaction($company->id, "{$reference}:charges:{$suffix}");

                continue;
            }

            $legReference = "{$reference}:charges:{$suffix}";
            $existing = Transaction::where('company_id', $company->id)
                ->where('reference_no', $legReference)
                ->first();

            // Same rule as the income beside it: once the vendor has approved
            // it, the courier editing its own record must not rewrite it.
            if ($existing && $existing->status === 'approved' && $mode !== self::MODE_AUTO_APPROVE) {
                $written++;

                continue;
            }

            Transaction::updateOrCreate(
                ['company_id' => $company->id, 'reference_no' => $legReference],
                [
                    'type' => 'expense',
                    'amount' => $amount,
                    'category_id' => $suffix === 'unitemised'
                        ? ($fallback ?: $this->chargeCategoryId($company, $label))
                        : $this->chargeCategoryId($company, $label),
                    'particulars' => "{$label} · {$cashout->vendor_name}"
                        .($cashout->reference_no ? " · {$cashout->reference_no}" : ''),
                    'date' => $cashout->date,
                    'payment_method' => $cashout->payment_method ?: 'bank',
                    'created_by_id' => $company->created_by_id,
                    'source' => 'courier_cashout',
                    'status' => $status,
                ],
            );

            $written++;
        }

        // The lumped row predates the legs. Left behind it doubles the charge,
        // which is exactly what a replay did the first time.
        $this->withdrawTransaction($company->id, "{$reference}:charges");

        return $written;
    }

    /**
     * The non-zero charge columns, labelled.
     *
     * @return array<string, array{0: string, 1: float}> suffix => [label, amount]
     */
    private function itemisedLegs(CodCashout $cashout): array
    {
        $legs = [];

        foreach (self::CHARGE_LINES as $column => [$label, $suffix]) {
            $legs[$suffix] = [$label, round((float) $cashout->{$column}, 2)];
        }

        return $legs;
    }

    /**
     * The vendor's own expense category for one kind of courier charge.
     *
     * Created on first use rather than seeded: a portal only needs the lines it
     * is actually charged, and six empty categories on every new shop would be
     * six things to tidy up.
     */
    private function chargeCategoryId(Company $company, string $name): ?string
    {
        return Category::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $company->id, 'name' => $name, 'type' => 'expense'],
        )->id;
    }

    /**
     * Whether this company books COD as sales income when a parcel is
     * delivered — in which case the courier's later payment must not be booked
     * as income a second time.
     */
    private function alreadyBooksCodAsSales(string $companyId): bool
    {
        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        // ─── IF THE SHOP HAS SAID, BELIEVE IT ───────────────────────────────
        // The evidence test below only ever finds sales this app posted, from
        // the portal's own DMS sync, which needs the vendor's own credential. A
        // shop that keeps its sales any other way — including typing them in —
        // could never answer yes, so the courier's payment went on being its
        // income alongside its own entries, and the courier's figure is the
        // larger one.
        //
        // `records_own_sales` is that answer, given directly. Null means nobody
        // has said, and the evidence test decides as before.
        if ($config?->records_own_sales !== null) {
            return (bool) $config->records_own_sales;
        }

        if (! $config || ! $config->post_transactions || ! $config->isVendorSide()) {
            return false;
        }

        // ─── THE FLAG IS AN INTENTION; THIS IS THE FACT ─────────────────────
        // `post_transactions` says the portal books its own COD sales when a
        // parcel is delivered. Only `postVendorTrade` does that, and only from
        // inside the portal's own DMS sync — which needs the vendor's own DMS
        // credential. A shop that never gets one posts nothing, ever.
        //
        // Trusting the flag alone then produced the worst outcome available:
        // the sales pipeline posted nothing because it never ran, and this
        // refused to post because it assumed the pipeline had. Zero income and
        // zero expenses on a company with real settled money.
        //
        // So the question is not "is it configured to post its own sales" but
        // "has it ever actually posted one". If it has, the cashout settles a
        // receivable those sales created and must not be income again. If it
        // has not, this settlement is the only record the money exists.
        return Transaction::where('company_id', $companyId)
            ->where('reference_no', 'like', 'dms_sales:%')
            ->exists();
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
     * @return array{0: Company, 1: string}|null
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

    /** Remove the receipt, its charges entry, and the settlement copy. */
    private function withdraw(string $companyId, string $reference): void
    {
        $this->withdrawTransaction($companyId, $reference);
        // The expenses only ever described charges taken out of a payment the
        // courier has now unmade, so they go with the income.
        $this->withdrawChargeLegs($companyId, $reference);

        // The settlement copy goes with it — it only ever described a payment
        // the courier has now unmade.
        $cashoutId = str_replace('courier_cashout:', '', $reference);
        $source = CodCashout::withoutGlobalScopes()->find($cashoutId);

        if ($source) {
            self::$mirroring = true;
            try {
                $copies = CodCashout::where('company_id', $companyId)
                    ->where('reference_no', $source->invoice_no ?: "courier:{$source->id}")
                    ->get();

                foreach ($copies as $copy) {
                    // Only the copied rows go. The file itself is the
                    // courier's and is still referenced by their own record.
                    Attachment::withoutGlobalScopes()
                        ->where('entity_type', 'cod_cashouts')
                        ->where('entity_id', $copy->id)
                        ->where('company_id', $companyId)
                        ->delete();

                    $copy->delete();
                }
            } finally {
                self::$mirroring = false;
            }
        }
    }
}
