<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutCancelledInvoice;
use App\Models\CodCashout;
use App\Services\Dms\VendorName;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The charges of a vendor's cancelled and return invoices, taken off its next
 * payment as the cashout's cancellation charge.
 *
 * The DMS calls such an invoice Unpaid until somebody presses Paid there, and
 * that is seldom done: held against December 2026, cashouts that had taken
 * exactly these charges left every one of them Unpaid. So the status alone
 * would charge a vendor twice. What was taken from here is written down, and
 * what was taken by hand is told by the day of the last cashout that has a
 * cancellation charge.
 */
class CancelledCharges
{
    public function __construct(private readonly CashoutsFromInvoices $filler) {}

    /**
     * The unpaid ones no cashout is known to have taken, oldest first.
     * `earlier` marks those that a cashout made by hand may have.
     *
     * @param  list<array<string, mixed>>  $unpaid  as the DMS lists them for this vendor
     * @return array{rows: list<array{number: string, issued_on: string, parcels: int, charge: float, earlier: bool}>, taken_on: ?string}
     */
    public function open(string $companyId, string $vendor, array $unpaid): array
    {
        $taken = CashoutCancelledInvoice::where('company_id', $companyId)
            ->whereIn('number', array_column($unpaid, 'number'))
            ->whereHas('cashout', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->get()->filter(fn (CashoutCancelledInvoice $c) => VendorName::same($c->vendor_name, $vendor))->pluck('number')->all();
        $last = $this->lastByHand($companyId, $vendor);

        $rows = [];
        foreach ($unpaid as $row) {
            $charge = round($row['pickup_charge'] + $row['inside_charge'] + $row['outside_charge'], 2);
            if ($charge <= 0 || in_array($row['number'], $taken, true)) {
                continue;
            }
            $rows[] = [
                'number' => $row['number'], 'issued_on' => $row['issued_on'], 'parcels' => $row['parcels'], 'charge' => $charge,
                'earlier' => $last !== null && $row['issued_on'] <= $last,
            ];
        }
        usort($rows, fn (array $a, array $b) => [$a['issued_on'], (int) $a['number']] <=> [$b['issued_on'], (int) $b['number']]);

        return ['rows' => $rows, 'taken_on' => $last];
    }

    /**
     * Take the charges off a waiting cashout.
     *
     * @param  list<array{number: string, issued_on: string, charge: float}>  $rows
     */
    public function take(CodCashout $cashout, string $vendor, array $rows): CodCashout
    {
        return DB::transaction(function () use ($cashout, $vendor, $rows) {
            $cashout = CodCashout::whereKey($cashout->id)->lockForUpdate()->firstOrFail();
            $sum = round(array_sum(array_column($rows, 'charge')), 2);
            if ($cashout->status !== 'pending' || ! empty($cashout->payment_lines)) {
                throw new RuntimeException('Its cashout is not waiting any more.');
            }
            if ($sum >= (float) $cashout->cashout_amount) {
                throw new RuntimeException('Those charges are as much as the cashout pays.');
            }

            $line = 'Cancelled invoices: '.implode(', ', array_column($rows, 'number'));
            $cashout->update([
                'cancellation_charges' => round((float) $cashout->cancellation_charges + $sum, 2),
                'cashout_amount' => round((float) $cashout->cashout_amount - $sum, 2),
                'description' => mb_strimwidth(trim($cashout->description."\n".$line), 0, 1000, '…'),
            ]);
            foreach ($rows as $row) {
                CashoutCancelledInvoice::create([
                    'company_id' => $cashout->company_id, 'cod_cashout_id' => $cashout->id, 'vendor_name' => $vendor,
                    'number' => $row['number'], 'issued_on' => $row['issued_on'], 'charge' => $row['charge'],
                ]);
            }

            return $cashout;
        });
    }

    /** A person lowered the charge on the cashout, so it no longer says which invoices it took. */
    public static function changed(CodCashout $cashout): void
    {
        $rows = CashoutCancelledInvoice::where('cod_cashout_id', $cashout->id);
        if ((float) $cashout->cancellation_charges < round((float) $rows->sum('charge'), 2)) {
            $rows->delete();
        }
    }

    /** The day of the vendor's last cashout with a cancellation charge that nobody wrote numbers down for. */
    private function lastByHand(string $companyId, string $vendor): ?string
    {
        $books = $this->filler->vendorName($companyId, $vendor);

        return CodCashout::where('company_id', $companyId)->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->where('cancellation_charges', '>', 0)->orWhere('additional_charges_label', 'like', '%cancel%'))
            ->whereNotIn('id', CashoutCancelledInvoice::where('company_id', $companyId)->select('cod_cashout_id'))
            ->orderByDesc('date')->get(['id', 'vendor_name', 'date'])
            ->first(fn (CodCashout $c) => VendorName::same($c->vendor_name, $vendor) || VendorName::same($c->vendor_name, $books))
            ?->date->toDateString();
    }
}
