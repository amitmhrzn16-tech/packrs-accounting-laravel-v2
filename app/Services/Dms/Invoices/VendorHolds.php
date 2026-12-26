<?php

namespace App\Services\Dms\Invoices;

use App\Models\CodCashout;
use App\Models\VendorHold;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Keeping back part of a vendor's COD, and paying it later.
 *
 * A hold takes its amount off the cashout's own COD. So that cashout settles
 * what is really paid out, the vendor's ledger still shows the held part as
 * owed, and no report takes it for a charge or for income. Releasing it makes
 * a waiting cashout for that amount, which is paid and approved like any other.
 */
class VendorHolds
{
    public function hold(CodCashout $cashout, float $amount, string $reason, ?string $userId): VendorHold
    {
        return DB::transaction(function () use ($cashout, $amount, $reason, $userId) {
            $cashout = CodCashout::whereKey($cashout->id)->lockForUpdate()->firstOrFail();
            $amount = round($amount, 2);
            $this->mustBeOpen($cashout);
            if ($amount <= 0 || $amount >= (float) $cashout->cashout_amount) {
                throw new RuntimeException('Hold less than the '.number_format((float) $cashout->cashout_amount, 2).' this cashout pays. To hold all of it, leave the cashout waiting.');
            }

            $cashout->update($this->moved($cashout, -$amount));

            return VendorHold::create([
                'company_id' => $cashout->company_id,
                'vendor_name' => $cashout->vendor_name,
                'cod_cashout_id' => $cashout->id,
                'reference_no' => $cashout->reference_no,
                'amount' => $amount,
                'reason' => trim($reason),
                'held_on' => $cashout->company->today()->toDateString(),
                'created_by' => $userId,
            ]);
        });
    }

    /** A mistake: the money goes back on the cashout it came off, while that is still waiting. */
    public function cancel(VendorHold $hold): VendorHold
    {
        return $this->whileHeld($hold, function (VendorHold $hold) {
            $cashout = CodCashout::whereKey($hold->cod_cashout_id)->lockForUpdate()->first();
            if (! $cashout || $cashout->status !== 'pending') {
                throw new RuntimeException('Its cashout is already paid, so release the hold instead.');
            }
            $this->mustBeOpen($cashout);
            $cashout->update($this->moved($cashout, $hold->amount));
            $hold->update(['cancelled_at' => now()]);
        });
    }

    /** A waiting cashout for the held amount, with no charges: those were taken the first time. */
    public function release(VendorHold $hold, ?string $userId): VendorHold
    {
        return $this->whileHeld($hold, function (VendorHold $hold) use ($userId) {
            $from = CodCashout::find($hold->cod_cashout_id);
            $cashout = CodCashout::create([
                'company_id' => $hold->company_id,
                'vendor_name' => $hold->vendor_name,
                'date' => $from?->company->today()->toDateString() ?? now()->toDateString(),
                'collection_amount' => $hold->amount,
                'total_cod_payment' => $hold->amount,
                'cashout_amount' => $hold->amount,
                'payment_method' => null,
                // Not an invoice number on its own, so the invoice still has one cashout.
                'reference_no' => mb_substr((string) ($hold->reference_no ?: $from?->invoice_no), 0, 94).' hold',
                'description' => mb_substr('Held back'.($from ? " from {$from->invoice_no}" : '').": {$hold->reason}", 0, 1000),
                'status' => 'pending',
                'created_by' => $userId,
            ]);
            $hold->update(['released_cashout_id' => $cashout->id]);
        });
    }

    /** What is off a cashout's COD now, held still or released since. */
    public static function on(CodCashout $cashout): float
    {
        return round((float) VendorHold::where('cod_cashout_id', $cashout->id)->standing()->sum('amount'), 2);
    }

    /**
     * The cashout was rejected or deleted, so it settles nothing and nothing
     * is kept back from it. A hold already paid out by a later cashout stays.
     */
    public static function drop(CodCashout $cashout): void
    {
        $holds = VendorHold::where('cod_cashout_id', $cashout->id)->standing()->get()
            ->filter(fn (VendorHold $h) => $h->state() === 'held');
        if ($holds->isEmpty()) {
            return;
        }
        if ($cashout->exists) {
            $cashout->updateQuietly((new self)->moved($cashout, round($holds->sum('amount'), 2)));
        }
        $holds->each(fn (VendorHold $h) => $h->update(['cancelled_at' => now()]));
    }

    /** @return array<string, float> */
    private function moved(CodCashout $cashout, float $by): array
    {
        $new = ['cashout_amount' => round((float) $cashout->cashout_amount + $by, 2)];
        foreach (['collection_amount', 'total_cod_payment'] as $field) {
            // Some cashouts hold the COD in only one of the two.
            if ((float) $cashout->{$field} > 0) {
                $new[$field] = round((float) $cashout->{$field} + $by, 2);
            }
        }

        return $new;
    }

    private function mustBeOpen(CodCashout $cashout): void
    {
        if ($cashout->status !== 'pending') {
            throw new RuntimeException('Only a waiting cashout can have part of it held.');
        }
        if (! empty($cashout->payment_lines)) {
            throw new RuntimeException('This cashout is split over several payment methods. Change it to one method first.');
        }
    }

    private function whileHeld(VendorHold $hold, \Closure $do): VendorHold
    {
        return DB::transaction(function () use ($hold, $do) {
            $hold = VendorHold::whereKey($hold->id)->lockForUpdate()->firstOrFail();
            if ($hold->state() !== 'held') {
                throw new RuntimeException("This hold is already {$hold->state()}.");
            }
            $do($hold);

            return $hold->fresh();
        });
    }
}
