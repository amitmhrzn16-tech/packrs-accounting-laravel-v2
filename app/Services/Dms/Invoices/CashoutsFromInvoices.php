<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutCancelledInvoice;
use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsInvoice;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\VendorBill;
use App\Models\VendorHold;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A pending cashout for every new DMS invoice.
 *
 * It does what the team did by hand: the invoice's number as the reference,
 * its COD, and its rider and courier charges as inside and outside valley
 * delivery. It pays nobody and approves nothing, and it leaves the payment
 * method empty, because only the person paying knows that.
 *
 * One invoice never gets two cashouts. The reference is looked for on every
 * cashout first, whoever made it. A cashout somebody deleted or rejected is
 * not made again.
 */
class CashoutsFromInvoices
{
    /** An invoice can change for some days after it was made. */
    private const DAYS_BACK = 14;

    /** A cashout is sometimes dated before its invoice. */
    private const REFERENCE_SLACK_DAYS = 60;

    public function __construct(private readonly InvoiceReader $reader) {}

    /** @return array{read: int, made: int, updated: int} */
    public function run(CashoutInvoiceSetting $setting, bool $withBills = false): array
    {
        $company = $setting->company;
        $config = self::courierConfig($company->id)
            ?? throw new RuntimeException('This company has no DMS connection to read invoices from.');

        $today = $company->today()->toDateString();
        $from = max(
            $setting->start_from?->toDateString() ?? $today,
            $company->today()->subDays(self::DAYS_BACK)->toDateString(),
        );

        // Bills look further back than cashouts do, so once a day the reading does too.
        $readFrom = $withBills && $setting->bills_from
            ? min($from, max($setting->bills_from->toDateString(), $company->today()->subDays(VendorBills::DAYS_BACK)->toDateString()))
            : $from;

        // Read first and write after, so a slow panel holds no transaction open.
        $read = $this->reader->between($config, $readFrom, $today);

        return DB::transaction(fn () => $this->apply($setting, $company, $read, $readFrom, $today, $from));
    }

    /** The company's own DMS connection, when it is the courier and not one of its shops. */
    public static function courierConfig(string $companyId): ?DmsSyncConfig
    {
        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        return $config && ! $config->isVendorSide() && filled($config->dms_base_url) ? $config : null;
    }

    /**
     * @param  list<array<string, mixed>>  $read
     * @return array{read: int, made: int, updated: int}
     */
    private function apply(CashoutInvoiceSetting $setting, Company $company, array $read, string $from, string $today, string $cashoutsFrom): array
    {
        // Somebody may have switched it off, or approved a cashout, while the DMS was read.
        if (! CashoutInvoiceSetting::whereKey($setting->id)->lockForUpdate()->value('enabled')) {
            return ['read' => 0, 'made' => 0, 'updated' => 0];
        }

        $numbers = array_column($read, 'number');
        $stored = DmsInvoice::where('company_id', $company->id)
            ->where(fn ($q) => $q->whereIn('number', $numbers)
                ->orWhere(fn ($q) => $q->whereDateFrom('issued_on', $from)->whereDateUpTo('issued_on', $today)))
            ->get()->keyBy('number');
        if ($read === [] && $stored->isNotEmpty()) {
            throw new RuntimeException('The DMS showed no invoices at all for days that had some. Nothing was changed.');
        }
        $byReference = $this->cashoutsByReference($company->id, $from);
        $made = $updated = 0;

        // Oldest first, so the document numbers run the way the invoices do.
        foreach (collect($read)->sortBy(fn ($r) => (int) $r['number']) as $row) {
            $invoice = $stored->get($row['number']) ?? new DmsInvoice(['company_id' => $company->id]);
            $was = $invoice->exists ? clone $invoice : null;
            $invoice->fill($row + ['read_at' => now(), 'gone_at' => null]);

            $cashout = $byReference->get($row['number']);
            if ($cashout) {
                if ($invoice->cod_cashout_id !== $cashout->id) {
                    $invoice->fill(['cod_cashout_id' => $cashout->id, 'made_here' => false]);
                }
            } elseif ($invoice->cod_cashout_id === null && $row['issued_on'] >= $cashoutsFrom && $this->wants($setting, $invoice)) {
                $cashout = $this->make($setting, $company, $invoice);
                $invoice->made_here = true;
                $made++;
            }
            $invoice->save();

            if ($was && $cashout && $invoice->made_here && $this->follow($cashout, $was, $invoice)) {
                $updated++;
            }
        }

        // In the DMS's bin, or moved to another day. The cashout stays for a person to look at.
        DmsInvoice::where('company_id', $company->id)->whereNull('gone_at')->whereNotIn('number', $numbers)
            ->whereDateFrom('issued_on', $from)->whereDateUpTo('issued_on', $today)
            ->update(['gone_at' => now()]);

        return ['read' => count($read), 'made' => $made, 'updated' => $updated];
    }

    /** @return Collection<string, CodCashout> */
    private function cashoutsByReference(string $companyId, string $from): Collection
    {
        $found = collect();
        CodCashout::where('company_id', $companyId)
            ->whereDateFrom('date', CarbonImmutable::parse($from)->subDays(self::REFERENCE_SLACK_DAYS)->toDateString())
            ->whereNotNull('reference_no')
            // A rejected cashout is still an answer to the invoice; a live one wins over it.
            ->orderByRaw("CASE WHEN status = 'cancelled' THEN 0 ELSE 1 END")
            ->lockForUpdate()->get()
            ->each(function (CodCashout $c) use ($found) {
                foreach (InvoiceNumbers::in($c->reference_no) as $number) {
                    $found->put($number, $c);
                }
            });

        return $found;
    }

    private function wants(CashoutInvoiceSetting $setting, DmsInvoice $invoice): bool
    {
        return $invoice->vendor_bill_id === null && $this->payable($setting, $invoice) > 0 && ! $setting->skips($invoice->vendor_name);
    }

    private function payable(CashoutInvoiceSetting $setting, DmsInvoice $invoice): float
    {
        return round($invoice->total() - $setting->banking_charge, 2);
    }

    /** The cashout for one invoice. Pending, unpaid, and nobody's approval. */
    public function make(CashoutInvoiceSetting $setting, Company $company, DmsInvoice $invoice): CodCashout
    {
        $payable = $this->payable($setting, $invoice);
        if ($payable <= 0) {
            throw new RuntimeException('Its charges are as much as its COD, so there is nothing to pay out.');
        }

        $cashout = CodCashout::create([
            'company_id' => $company->id,
            'vendor_name' => $this->vendorName($company->id, $invoice->vendor_name),
            'date' => $invoice->issued_on->toDateString(),
            'collection_amount' => $invoice->cod,
            'total_cod_payment' => $invoice->cod,
            'inside_valley_charges' => $invoice->inside_charge,
            'outside_valley_charges' => $invoice->outside_charge,
            'banking_charges' => $setting->banking_charge,
            'cashout_amount' => $payable,
            'payment_method' => null,
            'reference_no' => $invoice->number,
            'status' => 'pending',
            'created_by' => $setting->enabled_by ?? $company->created_by_id,
        ] + self::extras($invoice->pickup_charge > 0 ? [['label' => 'Pickup', 'amount' => $invoice->pickup_charge]] : []));

        $invoice->cod_cashout_id = $cashout->id;

        return $cashout;
    }

    /**
     * Several charges with a reason each, and the one total and label the
     * reports, the exports and the vendor's own books have always read.
     *
     * @param  list<array{label: string, amount: float|int|string}>|null  $lines
     * @return array{extra_charges: ?array, additional_charges: float, additional_charges_label: ?string}
     */
    public static function extras(?array $lines): array
    {
        $lines = array_map(
            fn (array $l) => ['label' => trim($l['label']), 'amount' => round((float) $l['amount'], 2)],
            array_values($lines ?? []),
        );

        return [
            'extra_charges' => $lines ?: null,
            'additional_charges' => round(array_sum(array_column($lines, 'amount')), 2),
            'additional_charges_label' => $lines ? mb_strimwidth(implode(', ', array_column($lines, 'label')), 0, 255, '…') : null,
        ];
    }

    /**
     * The DMS changed an invoice after its cashout was made.
     *
     * The cashout follows only while nobody has paid it or changed the
     * invoice's own figures on it. What people added stays: extra charges,
     * cancellation, the bank's charge, the notes. Anything else is left as it
     * is, and the page shows that the two differ.
     */
    private function follow(CodCashout $cashout, DmsInvoice $was, DmsInvoice $now): bool
    {
        $of = fn (DmsInvoice $i) => [$i->cod, $i->inside_charge, $i->outside_charge];
        // What is held was taken off this cashout's COD, not off the invoice's.
        $held = VendorHolds::on($cashout);
        $has = [round((float) $cashout->total_cod_payment + $held, 2), (float) $cashout->inside_valley_charges, (float) $cashout->outside_valley_charges];

        if ($of($was) === $of($now) || $has !== $of($was) || $cashout->status !== 'pending'
            || InvoiceNumbers::in($cashout->reference_no) !== [$now->number]) {
            return false;
        }

        $cod = round($now->cod - $held, 2);
        $payable = round($cod - $now->inside_charge - $now->outside_charge - (float) $cashout->commission
            - (float) $cashout->banking_charges - (float) $cashout->cancellation_charges - (float) $cashout->additional_charges, 2);
        // A split payment was agreed on the old amount, and nothing can be owed below nought.
        if ($payable <= 0 || ! empty($cashout->payment_lines)) {
            return false;
        }

        return $cashout->update([
            'collection_amount' => $cod, 'total_cod_payment' => $cod,
            'inside_valley_charges' => $now->inside_charge, 'outside_valley_charges' => $now->outside_charge,
            'cashout_amount' => $payable,
        ]);
    }

    /** The name the books use for this shop, where the DMS account says it is another. */
    public function vendorName(string $companyId, string $name): string
    {
        return $this->namer($companyId)($name);
    }

    /** The same for many names, with the accounts read once. @return callable(string): string */
    public function namer(string $companyId): callable
    {
        $books = [];
        foreach (DmsVendorAccount::where('company_id', $companyId)->get() as $account) {
            $books[VendorName::key($account->vendor_name)] ??= $account->settlementName();
        }

        return fn (string $name): string => $books[VendorName::key($name)] ?? $name;
    }

    /**
     * One payment for several of a vendor's invoices, the way the team writes
     * it: the numbers side by side and the amounts together.
     *
     * @param  Collection<int, CodCashout>  $others
     */
    public function combine(CodCashout $into, Collection $others): CodCashout
    {
        $all = collect([$into])->concat($others);
        foreach ($all as $c) {
            if ($c->status !== 'pending' || InvoiceNumbers::in($c->reference_no) === []) {
                throw new RuntimeException('Only waiting cashouts that have an invoice number can be put together.');
            }
            if (! VendorName::same($c->vendor_name, $into->vendor_name)) {
                throw new RuntimeException('These are for different vendors.');
            }
            if (! empty($c->payment_lines) || filled($c->payment_method)) {
                throw new RuntimeException("The cashout for {$c->reference_no} already has a payment method. Put them together before choosing one.");
            }
        }

        $sum = fn (string $field): float => round($all->sum(fn (CodCashout $c) => (float) $c->{$field}), 2);
        $lines = $all->flatMap(fn (CodCashout $c) => self::linesOf($c))->all();
        $values = [
            'collection_amount' => $sum('collection_amount'),
            'total_cod_payment' => $sum('total_cod_payment'),
            'commission' => $sum('commission'),
            'inside_valley_charges' => $sum('inside_valley_charges'),
            'outside_valley_charges' => $sum('outside_valley_charges'),
            'cancellation_charges' => $sum('cancellation_charges'),
            // One transfer, so the bank takes its charge once.
            'banking_charges' => round((float) $all->max(fn (CodCashout $c) => (float) $c->banking_charges), 2),
            'reference_no' => InvoiceNumbers::join($all->flatMap(fn (CodCashout $c) => InvoiceNumbers::in($c->reference_no))->all()),
            'description' => $all->pluck('description')->filter()->implode("\n") ?: null,
        ] + self::extras($lines);
        $values['cashout_amount'] = round($values['total_cod_payment'] - $values['commission'] - $values['inside_valley_charges']
            - $values['outside_valley_charges'] - $values['cancellation_charges'] - $values['banking_charges'] - $values['additional_charges'], 2);

        if (strlen($values['reference_no']) > 100) {
            throw new RuntimeException('That is more invoices than one cashout can name.');
        }
        if ($values['cashout_amount'] < 0) {
            throw new RuntimeException('Their charges are more than their COD.');
        }

        return DB::transaction(function () use ($into, $others, $values) {
            DmsInvoice::where('company_id', $into->company_id)->whereIn('cod_cashout_id', $others->modelKeys())
                ->update(['cod_cashout_id' => $into->id]);
            VendorBill::where('company_id', $into->company_id)->whereIn('cod_cashout_id', $others->modelKeys())
                ->update(['cod_cashout_id' => $into->id]);
            VendorHold::whereIn('cod_cashout_id', $others->modelKeys())->update(['cod_cashout_id' => $into->id]);
            CashoutCancelledInvoice::whereIn('cod_cashout_id', $others->modelKeys())->update(['cod_cashout_id' => $into->id]);
            foreach ($others as $c) {
                $c->deletionReason = "Put together with {$into->invoice_no}";
                $c->delete();
            }
            $into->update($values);

            return $into->fresh();
        });
    }

    /** @return list<array{label: string, amount: float}> */
    public static function linesOf(CodCashout $cashout): array
    {
        if ($cashout->extra_charges) {
            return $cashout->extra_charges;
        }
        $amount = (float) $cashout->additional_charges;

        return $amount > 0 ? [['label' => $cashout->additional_charges_label ?: 'Additional', 'amount' => $amount]] : [];
    }
}
