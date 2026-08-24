<?php

namespace App\Observers;

use App\Models\CodCashout;
use App\Models\DmsVendorAccount;
use App\Models\DmsVendorLedgerEntry;
use App\Services\Vendors\CashoutMirror;
use App\Services\Vendors\VendorShopWebhookNotifier;

/**
 * Mirrors a COD cashout onto the vendor's DMS ledger, so paying a vendor
 * actually reduces what we owe them.
 *
 * Without this the ledger only ever grows: the sync adds collected COD and
 * nothing takes it away, and a "vendor statement" that never settles is worse
 * than none at all.
 *
 * Only a completed cashout counts — a pending or cancelled one has moved no
 * money, so it must not reduce the payable. A cashout that later changes status
 * or amount rewrites its own entry rather than adding a second, and one that
 * moves back out of `completed` removes it.
 */
class CodCashoutLedgerObserver
{
    public function saved(CodCashout $cashout): void
    {
        $this->sync($cashout);

        // The vendor's own books, if it has a portal. Separate concern from the
        // courier's ledger above — that tracks what we owe, this records what
        // they received.
        app(CashoutMirror::class)->reflect($cashout);

        // And the vendor's shop, if it is a separate system. Same fact, third
        // audience: the mirror writes into a portal we host, this tells a system
        // we don't. Queued, not sent — see VendorShopWebhookNotifier.
        app(VendorShopWebhookNotifier::class)->cashoutSettled($cashout);
    }

    public function deleted(CodCashout $cashout): void
    {
        $this->remove($cashout);
        app(CashoutMirror::class)->withdrawFor($cashout);

        // Anything not yet handed to the shop is withdrawn. One already sent
        // stands: there is no "unsettle" event, and inventing one would have
        // the shop reverse a payment it can see in its bank.
        app(VendorShopWebhookNotifier::class)
            ->withdrawUnsent('cod_cashout', (string) $cashout->getKey());
    }

    private function sync(CodCashout $cashout): void
    {
        if ($cashout->status !== 'completed') {
            $this->remove($cashout);

            return;
        }

        // The vendor is free text on a cashout, so the match is by name — the
        // same key the ledger and the sync already agree on.
        $account = DmsVendorAccount::where('company_id', $cashout->company_id)
            ->whereRaw('LOWER(COALESCE(cashout_vendor_name, vendor_name)) = ?', [
                mb_strtolower(trim((string) $cashout->vendor_name)),
            ])
            ->first();

        $amount = (float) $cashout->total_cod_payment ?: (float) $cashout->cashout_amount;

        if (abs($amount) < 0.01) {
            $this->remove($cashout);

            return;
        }

        DmsVendorLedgerEntry::updateOrCreate(
            [
                'company_id' => $cashout->company_id,
                'dedupe_key' => $this->key($cashout),
            ],
            [
                'dms_vendor_account_id' => $account?->id,
                'vendor_name' => $account?->vendor_name ?? $cashout->vendor_name,
                'date' => $cashout->date,
                'entry_type' => DmsVendorLedgerEntry::TYPE_CASHOUT,
                // Negative: paying the vendor reduces what we owe them.
                'amount' => -abs(round($amount, 2)),
                'package_count' => 0,
                'source' => 'cod_cashout',
                'source_id' => $cashout->id,
                'description' => 'COD cashout'.($cashout->reference_no ? " · {$cashout->reference_no}" : ''),
            ],
        );
    }

    private function remove(CodCashout $cashout): void
    {
        DmsVendorLedgerEntry::where('company_id', $cashout->company_id)
            ->where('dedupe_key', $this->key($cashout))
            ->delete();
    }

    private function key(CodCashout $cashout): string
    {
        return "cod_cashout:{$cashout->id}";
    }
}
