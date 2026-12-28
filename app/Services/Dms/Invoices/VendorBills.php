<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutInvoiceSetting;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsCodReportVendor;
use App\Models\DmsInvoice;
use App\Models\Transaction;
use App\Models\VendorBill;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsCodReportService;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\VendorName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Delivery charges that no COD covers.
 *
 * A vendor whose parcels are prepaid has a DMS invoice with charges and no
 * COD. No cashout comes of it, so nothing asked for that money. This lists
 * those invoices each day, turns the ones a person picks into one bill, and
 * holds them against the DMS's COD report.
 *
 * It bills nobody by itself, and it sends nothing. An invoice is on one bill
 * or in one cashout, never on two and never in both.
 */
class VendorBills
{
    /** How far back an unpaid invoice can still be listed, and the days the COD report is read for. */
    public const DAYS_BACK = 30;

    public function __construct(private readonly CashoutsFromInvoices $cashouts) {}

    /** The DMS's COD report for the last 30 days, once a day. */
    public function readReport(CashoutInvoiceSetting $setting): void
    {
        $config = CashoutsFromInvoices::courierConfig($setting->company_id);
        $client = $config ? app(DmsClientFactory::class)->for($config) : null;
        if (! $client instanceof DmsVendorClient) {
            throw new RuntimeException('This company has no DMS connection to read the COD report from.');
        }

        $today = $setting->company->today()->toImmutable();
        $from = $today->subDays(self::DAYS_BACK)->toDateString();
        $result = (new DmsCodReportService($client))->refresh($config, $from, $today->toDateString());
        if (! $result['ok']) {
            throw new RuntimeException("The COD report could not be read. {$result['error']}");
        }

        $setting->update(['report_from' => $from, 'report_to' => $today->toDateString()]);
    }

    /**
     * Invoices whose charges are more than their COD, that nothing has settled.
     *
     * @return Collection<int, DmsInvoice>
     */
    public function unbilled(CashoutInvoiceSetting $setting, Company $company): Collection
    {
        $from = max($setting->bills_from?->toDateString() ?? '', $company->today()->subDays(self::DAYS_BACK)->toDateString());

        return DmsInvoice::where('company_id', $company->id)->with('cashout:id,status')
            ->whereDateFrom('issued_on', $from)->whereNull('gone_at')->whereNull('vendor_bill_id')
            ->orderBy('issued_on')->orderBy('number')->get()
            ->filter(fn (DmsInvoice $i) => $this->refusal($setting, $i) === null)->values();
    }

    /** Why an invoice can't go on a bill, or null when it can. */
    private function refusal(CashoutInvoiceSetting $setting, DmsInvoice $invoice): ?string
    {
        return match (true) {
            $invoice->vendor_bill_id !== null => 'is already on a bill',
            $invoice->gone_at !== null => 'is no longer in the DMS',
            $invoice->cashout !== null && $invoice->cashout->status !== 'cancelled' => 'is already in a cashout',
            $invoice->owed() <= 0 => 'has nothing left to bill',
            $setting->skips($invoice->vendor_name) => 'is for a vendor that is left out',
            default => null,
        };
    }

    /**
     * One bill for a vendor's invoices.
     *
     * @param  list<string>  $invoiceIds
     * @param  list<array{label: string, amount: float|int|string}>  $extras
     */
    public function make(Company $company, array $invoiceIds, array $extras, string $userId): VendorBill
    {
        return DB::transaction(function () use ($company, $invoiceIds, $extras, $userId) {
            // One at a time for a company, so two people pressing together can't bill one invoice twice.
            $setting = CashoutInvoiceSetting::where('company_id', $company->id)->lockForUpdate()->first();
            if (! $setting?->bills_enabled) {
                throw new RuntimeException('Delivery bills are switched off.');
            }

            $invoices = DmsInvoice::where('company_id', $company->id)->with('cashout:id,status')
                ->whereIn('id', $invoiceIds)->orderBy('issued_on')->orderBy('number')->lockForUpdate()->get();
            if ($invoices->count() !== count(array_unique($invoiceIds))) {
                throw new RuntimeException('One of these invoices is not here any more. Open the page again.');
            }
            $vendor = $invoices->first()->vendor_name;
            foreach ($invoices as $i) {
                if ($why = $this->refusal($setting, $i)) {
                    throw new RuntimeException("Invoice {$i->number} {$why}.");
                }
                if (! VendorName::same($i->vendor_name, $vendor)) {
                    throw new RuntimeException('These invoices are for different vendors.');
                }
                if ($first = InvoiceNumbers::paidBy($company->id, [$i->number])) {
                    throw new RuntimeException("Invoice {$i->number} is already in a cashout, {$first->invoice_no}.");
                }
            }

            $lines = $invoices->map(fn (DmsInvoice $i) => [
                'number' => $i->number, 'issued_on' => $i->issued_on->toDateString(), 'parcels' => $i->parcels,
                'charges' => $i->charges(), 'cod' => $i->cod, 'amount' => $i->owed(),
            ])->concat(collect($extras)->map(fn (array $l) => [
                'label' => trim($l['label']), 'amount' => round((float) $l['amount'], 2),
            ]))->all();

            $bill = VendorBill::create([
                'company_id' => $company->id,
                'bill_no' => $this->nextNumber($company),
                'vendor_name' => $this->cashouts->vendorName($company->id, $vendor),
                'billed_on' => $company->today()->toDateString(),
                'amount' => round(array_sum(array_column($lines, 'amount')), 2),
                'lines' => $lines,
                'created_by' => $userId,
            ]);
            DmsInvoice::whereKey($invoices->modelKeys())->update(['vendor_bill_id' => $bill->id]);

            return $bill;
        });
    }

    /** The money came in: an income entry, pending like any other, and the bill is closed by it. */
    public function pay(VendorBill $bill, string $date, string $method, ?string $reference, string $userId): VendorBill
    {
        return $this->whileOpen($bill, function (VendorBill $bill) use ($date, $method, $reference, $userId) {
            $entry = Transaction::create([
                'company_id' => $bill->company_id,
                'type' => 'income',
                'amount' => $bill->amount,
                'category_id' => Category::deliveryCharges($bill->company_id)->id,
                'particulars' => "{$bill->label()}, {$bill->vendor_name}",
                'date' => $date,
                'payment_method' => $method,
                'reference_no' => $reference ?: $bill->bill_no,
                'source' => VendorBill::SOURCE,
                'source_id' => $bill->id,
                'status' => 'pending',
                'created_by_id' => $userId,
            ]);
            $bill->update(['transaction_id' => $entry->id]);
        });
    }

    /** Taken off what the vendor is paid next, as one named charge on that cashout. */
    public function takeOff(VendorBill $bill, string $cashoutId): VendorBill
    {
        return $this->whileOpen($bill, function (VendorBill $bill) use ($cashoutId) {
            $cashout = CodCashout::where('company_id', $bill->company_id)->lockForUpdate()->findOrFail($cashoutId);
            if (! $this->canTake($bill, $cashout)) {
                throw new RuntimeException('Pick a waiting cashout of this vendor that is large enough and has no payment method yet.');
            }

            $cashout->update(CashoutsFromInvoices::extras([
                ...CashoutsFromInvoices::linesOf($cashout), ['label' => $bill->label(), 'amount' => $bill->amount],
            ]) + ['cashout_amount' => round((float) $cashout->cashout_amount - $bill->amount, 2)]);
            $bill->update(['cod_cashout_id' => $cashout->id]);
        });
    }

    public function canTake(VendorBill $bill, CodCashout $cashout): bool
    {
        // With a method chosen, the charge is already booked as income on that method.
        return $cashout->status === 'pending' && blank($cashout->payment_method) && empty($cashout->payment_lines)
            && VendorName::same($cashout->vendor_name, $bill->vendor_name)
            && (float) $cashout->cashout_amount > $bill->amount;
    }

    /** Its invoices go back on the list. */
    public function cancel(VendorBill $bill, string $reason): VendorBill
    {
        return $this->whileOpen($bill, function (VendorBill $bill) use ($reason) {
            DmsInvoice::where('vendor_bill_id', $bill->id)->update(['vendor_bill_id' => null]);
            $bill->update(['cancelled_at' => now(), 'cancel_reason' => $reason]);
        });
    }

    private function whileOpen(VendorBill $bill, \Closure $do): VendorBill
    {
        return DB::transaction(function () use ($bill, $do) {
            $bill = VendorBill::whereKey($bill->id)->lockForUpdate()->firstOrFail();
            if ($bill->state() !== 'open') {
                throw new RuntimeException("Bill {$bill->bill_no} is already ".str_replace('_', ' ', $bill->state()).'.');
            }
            $do($bill);

            return $bill->fresh();
        });
    }

    /**
     * The COD report's word on each vendor, beside ours.
     *
     * Its "pending delivery charges" are the unpaid invoices and the unpaid
     * return invoices. Return invoices are not read here, so a report that
     * says more usually means returns.
     *
     * @return array{vendors: Collection<string, array{waiting: float, more: float}>, not_invoiced: list<array{vendor_name: string, parcels: int, more: float}>}
     */
    public function report(CashoutInvoiceSetting $setting): array
    {
        if (! $setting->report_from || ! $setting->report_to) {
            return ['vendors' => collect(), 'not_invoiced' => []];
        }

        $ours = DmsInvoice::where('company_id', $setting->company_id)->whereNull('gone_at')->where('paid_in_dms', false)
            ->whereDateFrom('issued_on', $setting->report_from->toDateString())->get()
            ->groupBy(fn (DmsInvoice $i) => VendorName::key($i->vendor_name))
            ->map(fn (Collection $all) => $all->sum(fn (DmsInvoice $i) => $i->charges()));

        $rows = fn () => DmsCodReportVendor::where('company_id', $setting->company_id)
            ->whereDateOn('from_date', $setting->report_from->toDateString())
            ->whereDateOn('to_date', $setting->report_to->toDateString());
        $more = fn (DmsCodReportVendor $r): float => round((float) $r->total_pending_delivery_charges - ($ours[VendorName::key($r->vendor_name)] ?? 0), 2);

        return [
            'vendors' => $rows()->get()->mapWithKeys(fn (DmsCodReportVendor $r) => [VendorName::key($r->vendor_name) => [
                'waiting' => (float) $r->total_pending_delivery_charges, 'more' => $more($r),
            ]]),
            'not_invoiced' => $rows()->zeroCodToBill()->orderByDesc('total_left_for_invoice')->orderBy('vendor_name')->get()
                ->map(fn (DmsCodReportVendor $r) => [
                    'vendor_name' => $r->vendor_name, 'parcels' => (int) $r->total_left_for_invoice, 'more' => max(0, $more($r)),
                ])->filter(fn (array $r) => $r['parcels'] > 0 || $r['more'] > 0)->values()->all(),
        ];
    }

    private function nextNumber(Company $company): string
    {
        $prefix = 'VB-'.$company->today()->format('Y').'-';
        $last = VendorBill::where('company_id', $company->id)->where('bill_no', 'like', $prefix.'%')->max('bill_no');

        return $prefix.str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 5, '0', STR_PAD_LEFT);
    }
}
