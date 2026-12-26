<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsCodReportVendor;
use App\Models\DmsInvoice;
use App\Models\DmsInvoiceRequest;
use App\Models\DmsReadyVendor;
use App\Models\DmsSyncConfig;
use App\Services\Dms\VendorName;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

    /** How long the vendors due may be read for at once. The panel takes some seconds for each. */
    private const READ_SECONDS = 360;

    public function __construct(
        private readonly GenerateForm $form,
        private readonly InvoiceReader $reader,
        private readonly CashoutsFromInvoices $filler,
        private readonly VendorHolds $holds,
        private readonly CancelledCharges $cancelled,
    ) {}

    /**
     * Vendors with parcels waiting for an invoice, from the DMS's COD report,
     * with the day each one's invoice is due. Those due now come first, with
     * what the DMS would really put on the invoice (see `readDue`).
     *
     * @return list<array<string, mixed>>
     */
    public function ready(CashoutInvoiceSetting $setting): array
    {
        if (! $setting->report_from || ! $setting->report_to) {
            return [];
        }
        $next = new NextInvoice($setting->company, $this->filler->namer($setting->company_id));
        $exact = DmsReadyVendor::where('company_id', $setting->company_id)->get()->keyBy(fn (DmsReadyVendor $r) => VendorName::key($r->vendor_name));
        $since = DmsInvoice::where('company_id', $setting->company_id)->whereNull('gone_at')
            ->whereDateFrom('issued_on', $setting->report_to->toDateString())->get()
            ->groupBy(fn (DmsInvoice $i) => VendorName::key($i->vendor_name));
        $order = ['late' => 0, 'today' => 1, 'likely' => 2, 'later' => 3, 'none' => 4];

        return $this->reported($setting)
            ->map(function (DmsCodReportVendor $r) use ($next, $exact, $since, $setting) {
                $key = VendorName::key($r->vendor_name);
                $made = fn ($after) => ($since[$key] ?? collect())->filter(fn (DmsInvoice $i) => $i->created_at?->gt($after));
                $left = max(0, (int) $r->total_left_for_invoice - $made($r->fetched_at)->sum('parcels'));
                // An invoice made after it was read has taken those parcels.
                $read = isset($exact[$key]) && $made($exact[$key]->read_at)->isEmpty() ? $exact[$key] : null;

                return [
                    'vendor_name' => $r->vendor_name,
                    'parcels' => $left,
                    'amount' => max(0.0, round((float) $r->total_ready_to_bill_amount - $made($r->fetched_at)->sum('cod'), 2)),
                    'verified' => $read ? ['parcels' => $read->parcels, 'cod' => $read->cod, 'charges' => $read->charges] : null,
                    'due' => $next->of($r->vendor_name),
                    'last_parcel_on' => $r->last_package_created_date?->toDateString(),
                    'left_out' => $setting->skips($r->vendor_name),
                ];
            })
            ->filter(fn (array $r) => $r['parcels'] > 0 || ($r['verified']['parcels'] ?? 0) > 0)
            ->sortBy(fn (array $r) => [$order[$r['due']['state']], $r['due']['on'], -$r['amount'], $r['vendor_name']])->values()->all();
    }

    /**
     * What the DMS would put on an invoice now, for every vendor whose invoice
     * is due today, late or likely due. One vendor at a time, and not for ever.
     *
     * @return int how many were read
     */
    public function readDue(CashoutInvoiceSetting $setting): int
    {
        $next = new NextInvoice($setting->company, $this->filler->namer($setting->company_id));
        $due = $this->reported($setting)->map(fn (DmsCodReportVendor $r) => $r->vendor_name)
            ->filter(fn (string $name) => in_array($next->of($name)['state'], ['late', 'today', 'likely'], true));

        $form = $this->form->open($this->config($setting));
        $until = now()->addSeconds(self::READ_SECONDS);
        $kept = [];
        foreach ($due as $name) {
            if (now()->gt($until)) {
                break;
            }
            Sleep::for(300)->milliseconds();
            try {
                $parcels = $form->parcels($name)['parcels'];
            } catch (RuntimeException $e) {
                // One vendor the DMS can't show, as with two of one name, is no reason to skip the rest.
                Log::info("Ready to invoice: {$e->getMessage()}", ['company_id' => $setting->company_id]);

                continue;
            }
            $kept[] = DmsReadyVendor::updateOrCreate(['company_id' => $setting->company_id, 'vendor_name' => $name], [
                'parcels' => count($parcels),
                'cod' => round(array_sum(array_column($parcels, 'cod')), 2),
                'charges' => round(array_sum(array_column($parcels, 'pickup')) + array_sum(array_column($parcels, 'delivery')), 2),
                'read_at' => now(),
            ])->id;
        }
        DmsReadyVendor::where('company_id', $setting->company_id)->whereNotIn('id', $kept)->delete();

        return count($kept);
    }

    /** @return Collection<int, DmsCodReportVendor> */
    private function reported(CashoutInvoiceSetting $setting): Collection
    {
        return DmsCodReportVendor::where('company_id', $setting->company_id)
            ->whereDateOn('from_date', $setting->report_from?->toDateString())
            ->whereDateOn('to_date', $setting->report_to?->toDateString())
            ->where('total_left_for_invoice', '>', 0)->orderBy('vendor_name')->get();
    }

    /** @return array{vendor: string, parcels: list<array<string, mixed>>, more: bool, cancelled: ?array<string, mixed>} */
    public function parcels(CashoutInvoiceSetting $setting, string $vendor, ?string $from = null, ?string $to = null): array
    {
        $found = $this->form->open($this->config($setting))->parcels($vendor, $from, $to);
        try {
            // A vendor that is left out gets no cashout to take a charge off.
            $open = $setting->skips($vendor) || $found['parcels'] === [] ? ['rows' => [], 'taken_on' => null] : $this->openCancelled($setting, $vendor);
        } catch (RuntimeException|ConnectionException $e) {
            // The invoice can be made all the same, and the page says they are missing.
            Log::info("Cancelled invoices: {$e->getMessage()}", ['company_id' => $setting->company_id]);
            $open = null;
        }

        return $found + ['cancelled' => $open];
    }

    /** @return array{rows: list<array<string, mixed>>, taken_on: ?string} */
    private function openCancelled(CashoutInvoiceSetting $setting, string $vendor): array
    {
        return $this->cancelled->open($setting->company_id, $vendor, $this->form->unpaidCancelled($vendor));
    }

    /** @return array<string, string> parcel number => the day it was created, as far back as half a year */
    public function dates(Company $company, CashoutInvoiceSetting $setting, string $vendor): array
    {
        $today = $company->today()->toImmutable();

        return $this->form->open($this->config($setting))->createdDates($vendor, $today->subMonths(6)->toDateString(), $today->toDateString());
    }

    /**
     * @param  list<string>  $numbers  the parcels to put on it
     * @param  array{amount: float, reason: string}|null  $hold
     * @param  list<string>  $cancelled  the cancelled invoices whose charge comes off the payment
     * @return array{state: string, number: ?string, invoice: ?DmsInvoice, cashout: ?CodCashout, message: ?string}
     */
    public function make(Company $company, CashoutInvoiceSetting $setting, string $vendor, array $numbers, ?array $hold, string $userId, array $cancelled = []): array
    {
        $config = $this->config($setting);
        try {
            // One at a time for a company: two at once could put the same parcels on two invoices.
            return Cache::lock("dms-invoice:{$company->id}", 600)->block(2, fn () => $this->makeAlone($company, $setting, $config, $vendor, $numbers, $hold, $userId, $cancelled));
        } catch (LockTimeoutException) {
            throw new RuntimeException('Another invoice is being made right now. Try again in a minute.');
        }
    }

    private function makeAlone(Company $company, CashoutInvoiceSetting $setting, DmsSyncConfig $config, string $vendor, array $numbers, ?array $hold, string $userId, array $cancelled): array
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
        $charges = [];
        if ($cancelled !== []) {
            // Theirs too is read again, so a charge somebody took meanwhile is not taken twice.
            $charges = array_values(array_filter($this->openCancelled($setting, $vendor)['rows'], fn (array $r) => in_array($r['number'], $cancelled, true)));
            if (count($charges) !== count(array_unique($cancelled))) {
                throw new RuntimeException('Some of these cancelled invoices are paid or taken off already. Open the vendor again. Nothing was made.');
            }
            $sum = round(array_sum(array_column($charges, 'charge')), 2);
            if ($setting->skips($vendor) || $sum >= $payable) {
                throw new RuntimeException('The cancelled invoices come to as much as this invoice pays. Untick some of them. Nothing was made.');
            }
            $payable = round($payable - $sum, 2);
        }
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
        $notes = [];
        [$invoice, $cashout] = $this->store($company, $setting, $row);
        if ($charges) {
            try {
                $cashout ? $this->cancelled->take($cashout, $vendor, $charges) : throw new RuntimeException('It has no cashout to take them off.');
            } catch (RuntimeException $e) {
                $notes[] = 'The invoice was made, but the cancelled charges were not taken off. '.$e->getMessage();
            }
        }
        if ($hold) {
            try {
                $cashout ? $this->holds->hold($cashout, $hold['amount'], $hold['reason'], $userId) : throw new RuntimeException('It has no cashout to hold from.');
            } catch (RuntimeException $e) {
                $notes[] = 'The invoice was made, but nothing is held. '.$e->getMessage();
            }
        }

        return $this->result('made', $row['number'], $invoice->fresh(), $cashout?->fresh(), implode(' ', $notes) ?: null);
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
