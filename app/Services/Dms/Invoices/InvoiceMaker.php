<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsCodReportVendor;
use App\Models\DmsInvoice;
use App\Models\DmsInvoiceRequest;
use App\Models\DmsSyncConfig;
use App\Services\Dms\VendorName;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * A vendor's DMS invoice, made from here.
 *
 * Only ever for one vendor, for the parcels a person picked, when that person
 * presses the button. Nothing schedules it. The press is written down first,
 * the DMS is asked once, and whether the invoice exists is read off the DMS's
 * own list and never taken from its answer. Then its cashout is made the way
 * the hourly reading makes it, pending and unpaid.
 */
class InvoiceMaker
{
    /** After an answer that got lost, the DMS may still be working on it. */
    private const WAIT_MINUTES = 10;

    public function __construct(
        private readonly GenerateForm $form,
        private readonly InvoiceReader $reader,
        private readonly CashoutsFromInvoices $filler,
        private readonly VendorHolds $holds,
    ) {}

    /**
     * Vendors with parcels waiting for an invoice, from the DMS's COD report.
     * What was invoiced since that report was read is taken off.
     *
     * @param  list<string>  $today  vendors usually invoiced today
     * @return list<array{vendor_name: string, parcels: int, amount: float, usual_today: bool, left_out: bool}>
     */
    public function ready(CashoutInvoiceSetting $setting, array $today): array
    {
        if (! $setting->report_from || ! $setting->report_to) {
            return [];
        }
        $usual = array_fill_keys(array_map(VendorName::key(...), $today), true);
        $nameOf = $this->filler->namer($setting->company_id);
        $since = DmsInvoice::where('company_id', $setting->company_id)->whereNull('gone_at')
            ->whereDateFrom('issued_on', $setting->report_to->toDateString())->get()
            ->groupBy(fn (DmsInvoice $i) => VendorName::key($i->vendor_name));

        return DmsCodReportVendor::where('company_id', $setting->company_id)
            ->whereDateOn('from_date', $setting->report_from->toDateString())
            ->whereDateOn('to_date', $setting->report_to->toDateString())
            ->where('total_left_for_invoice', '>', 0)->get()
            ->map(function (DmsCodReportVendor $r) use ($usual, $nameOf, $since, $setting) {
                $after = ($since[VendorName::key($r->vendor_name)] ?? collect())->filter(fn (DmsInvoice $i) => $i->created_at?->gt($r->fetched_at));

                return [
                    'vendor_name' => $r->vendor_name,
                    'parcels' => max(0, (int) $r->total_left_for_invoice - $after->sum('parcels')),
                    'amount' => max(0.0, round((float) $r->total_ready_to_bill_amount - $after->sum('cod'), 2)),
                    'usual_today' => isset($usual[VendorName::key($r->vendor_name)]) || isset($usual[VendorName::key($nameOf($r->vendor_name))]),
                    'left_out' => $setting->skips($r->vendor_name),
                ];
            })
            ->filter(fn (array $r) => $r['parcels'] > 0)
            ->sortBy([['usual_today', 'desc'], ['amount', 'desc'], ['vendor_name', 'asc']])->values()->all();
    }

    /** @return array{vendor: string, parcels: list<array<string, mixed>>, more: bool} */
    public function parcels(CashoutInvoiceSetting $setting, string $vendor): array
    {
        return $this->form->open($this->config($setting))->parcels($vendor);
    }

    /**
     * @param  list<string>  $numbers  the parcels to put on it
     * @param  array{amount: float, reason: string}|null  $hold
     * @return array{state: string, number: ?string, invoice: ?DmsInvoice, cashout: ?CodCashout, message: ?string}
     */
    public function make(Company $company, CashoutInvoiceSetting $setting, string $vendor, array $numbers, ?array $hold, string $userId): array
    {
        $config = $this->config($setting);
        try {
            // One at a time for a company: two at once could put the same parcels on two invoices.
            return Cache::lock("dms-invoice:{$company->id}", 600)->block(2, fn () => $this->makeAlone($company, $setting, $config, $vendor, $numbers, $hold, $userId));
        } catch (LockTimeoutException) {
            throw new RuntimeException('Another invoice is being made right now. Try again in a minute.');
        }
    }

    private function makeAlone(Company $company, CashoutInvoiceSetting $setting, DmsSyncConfig $config, string $vendor, array $numbers, ?array $hold, string $userId): array
    {
        $unsure = DmsInvoiceRequest::where('company_id', $company->id)->whereIn('state', ['sent', 'unsure'])
            ->where('created_at', '>', now()->subMinutes(self::WAIT_MINUTES))->get()
            ->first(fn (DmsInvoiceRequest $r) => VendorName::same($r->vendor_name, $vendor));
        if ($unsure) {
            throw new RuntimeException('The DMS has not said yet whether the last invoice for this vendor was made. Look there first, or try again in '.self::WAIT_MINUTES.' minutes.');
        }

        // Read again now, because somebody may have invoiced some of them since the page was opened.
        $found = $this->form->open($config)->parcels($vendor);
        $picked = array_values(array_filter($found['parcels'], fn (array $p) => in_array($p['number'], $numbers, true)));
        if (count($picked) !== count(array_unique($numbers))) {
            throw new RuntimeException('Some of these parcels are no longer waiting for an invoice. Open the vendor again. Nothing was made.');
        }
        $payable = round(array_sum(array_column($picked, 'cod')) - array_sum(array_column($picked, 'pickup'))
            - array_sum(array_column($picked, 'delivery')) - $setting->banking_charge, 2);
        if ($hold && $hold['amount'] >= $payable) {
            throw new RuntimeException('Hold less than the '.number_format(max(0, $payable), 2).' this invoice pays. Nothing was made.');
        }

        $today = $company->today()->toDateString();
        $before = array_column($this->reader->between($config, $today, $today), 'number');

        $request = DmsInvoiceRequest::create([
            'company_id' => $company->id, 'vendor_name' => $found['vendor'], 'parcels' => array_column($picked, 'number'),
            'state' => 'sent', 'created_by' => $userId,
        ]);
        try {
            $this->form->send($request->parcels);
        } catch (\Throwable $e) {
            // It may have been made all the same. The list below says.
            report($e);
        }

        try {
            $row = $this->made($config, $today, $before, $found['vendor'], count($picked));
            if ($row === null) {
                return $this->notSeen($request, $vendor, $config);
            }
        } catch (\Throwable $e) {
            report($e);
            $request->update(['state' => 'unsure', 'note' => 'The DMS did not answer after it was asked.']);

            return $this->result('unsure', null, null, null, 'The DMS did not answer, so I can\'t tell whether the invoice was made. Look on its invoice page before trying again.');
        }

        $request->update(['state' => 'made', 'number' => $row['number']]);
        $note = null;
        [$invoice, $cashout] = $this->store($company, $setting, $row);
        if ($hold) {
            try {
                $cashout ? $this->holds->hold($cashout, $hold['amount'], $hold['reason'], $userId) : throw new RuntimeException('It has no cashout to hold from.');
            } catch (RuntimeException $e) {
                $note = 'The invoice was made, but nothing is held. '.$e->getMessage();
            }
        }

        return $this->result('made', $row['number'], $invoice->fresh(), $cashout?->fresh(), $note);
    }

    /** The new invoice on the DMS's own list: this vendor's, from today, with as many parcels, and not there before. */
    private function made(DmsSyncConfig $config, string $today, array $before, string $vendor, int $parcels): ?array
    {
        foreach ([0, 3] as $wait) {
            Sleep::for($wait)->seconds();
            $new = array_values(array_filter($this->reader->between($config, $today, $today), fn (array $i) => ! in_array($i['number'], $before, true)
                && VendorName::same($i['vendor_name'], $vendor) && $i['parcels'] === $parcels));
            if ($new !== []) {
                return $new[0];
            }
        }

        return null;
    }

    /** No invoice on the list. When its parcels still wait, it was not made, and that is safe to say. */
    private function notSeen(DmsInvoiceRequest $request, string $vendor, DmsSyncConfig $config): array
    {
        $waiting = array_column($this->form->open($config)->parcels($vendor)['parcels'], 'number');
        if (array_diff($request->parcels, $waiting) === []) {
            $request->update(['state' => 'refused', 'note' => 'The DMS made no invoice.']);

            return $this->result('refused', null, null, null, 'The DMS did not make the invoice. Its parcels are still waiting, and nothing was changed.');
        }
        $request->update(['state' => 'unsure', 'note' => 'The parcels left the list and no invoice was seen.']);

        return $this->result('unsure', null, null, null, 'The parcels are no longer waiting, but I can\'t find their invoice yet. Look on the DMS invoice page before trying again.');
    }

    /** @return array{DmsInvoice, ?CodCashout} */
    private function store(Company $company, CashoutInvoiceSetting $setting, array $row): array
    {
        return DB::transaction(function () use ($company, $setting, $row) {
            // The hourly reading takes this same lock, so the two never make a cashout each.
            CashoutInvoiceSetting::whereKey($setting->id)->lockForUpdate()->first();
            $invoice = DmsInvoice::where('company_id', $company->id)->where('number', $row['number'])->first()
                ?? new DmsInvoice(['company_id' => $company->id]);
            $invoice->fill($row + ['read_at' => now(), 'gone_at' => null]);

            $cashout = InvoiceNumbers::paidBy($company->id, [$row['number']]);
            if ($cashout) {
                $invoice->cod_cashout_id ??= $cashout->id;
            } elseif ($invoice->cod_cashout_id === null && ! $setting->skips($invoice->vendor_name)
                && round($invoice->total() - $setting->banking_charge, 2) > 0) {
                $cashout = $this->filler->make($setting, $company, $invoice);
                $invoice->made_here = true;
            }
            $invoice->save();

            return [$invoice, $cashout];
        });
    }

    private function config(CashoutInvoiceSetting $setting): DmsSyncConfig
    {
        if (! $setting->enabled || ! $setting->making_enabled || ! config('services.dms.live_sync')) {
            throw new RuntimeException('Making invoices from here is switched off.');
        }

        return CashoutsFromInvoices::courierConfig($setting->company_id)
            ?? throw new RuntimeException('This company has no DMS connection of its own.');
    }

    private function result(string $state, ?string $number, ?DmsInvoice $invoice, ?CodCashout $cashout, ?string $message): array
    {
        return compact('state', 'number', 'invoice', 'cashout', 'message');
    }
}
