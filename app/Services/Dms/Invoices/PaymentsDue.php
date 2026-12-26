<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsInvoice;
use App\Models\Vendor;
use App\Models\VendorInvoiceDay;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which vendor is due its COD on which day, from the DMS's invoices.
 *
 * A payment is due the day its invoice is made. Before that, a vendor's usual
 * days say when the next one is expected. An expected day is never a payment
 * to make: without its invoice nobody knows the amount.
 */
class PaymentsDue
{
    /** How far back an unpaid invoice still shows on today's list. */
    private const OVERDUE_DAYS = 14;

    private CashoutInvoiceSetting $setting;

    private CarbonImmutable $today;

    /** @var array<string, list<array<string, mixed>>> by the day they are due */
    private array $byDay = [];

    /** @var Collection<int, VendorInvoiceDay> */
    private Collection $usual;

    /** @param  Collection<int, Vendor>  $vendors */
    public function __construct(private readonly Company $company, private readonly Collection $vendors, private readonly CashoutsFromInvoices $filler) {}

    public function load(CarbonImmutable $from, CarbonImmutable $to): self
    {
        $this->setting = CashoutInvoiceSetting::for($this->company->id);
        $this->today = $this->company->today()->toImmutable();
        $this->usual = collect();
        if (! $this->setting->enabled) {
            return $this;
        }

        $this->usual = VendorInvoiceDay::where('company_id', $this->company->id)->orderBy('vendor_name')->get()
            ->filter(fn (VendorInvoiceDay $u) => $u->days !== [])->values();
        $since = $from->min($this->today->subDays(self::OVERDUE_DAYS));
        $invoices = DmsInvoice::where('company_id', $this->company->id)->whereNull('gone_at')->whereNull('vendor_bill_id')
            ->whereDateFrom('issued_on', $since->toDateString())->whereDateUpTo('issued_on', $to->toDateString())
            ->orderBy('issued_on')->orderBy('number')->get();
        $cashouts = $this->cashouts($invoices);
        $nameOf = $this->filler->namer($this->company->id);

        // One cashout can pay several invoices. It is due with the last of them, once.
        $groups = $invoices->groupBy(fn (DmsInvoice $i) => $cashouts->get($i->number)?->id ?? "none:{$i->number}");
        foreach ($groups as $group) {
            $last = $group->last();
            $cashout = $cashouts->get($last->number);
            // Rejected or deleted here, or left to a person: no longer a payment to make.
            if ($cashout?->status === 'cancelled' || (! $cashout && ($last->cod_cashout_id !== null || $this->setting->skips($last->vendor_name)))) {
                continue;
            }
            $amount = $cashout ? $cashout->net_payable : round($last->total() - $this->setting->banking_charge, 2);
            if ($amount <= 0) {
                continue;
            }
            $this->byDay[$last->issued_on->toDateString()][] = [
                'name' => $cashout->vendor_name ?? $nameOf($last->vendor_name),
                'numbers' => $group->pluck('number')->sort()->values()->all(),
                'amount' => round((float) $amount, 2),
                'cashout' => $cashout,
                'due_on' => $last->issued_on->toDateString(),
            ];
        }

        return $this;
    }

    /** Whether a cashout needs its DMS invoice here. */
    public function needsInvoice(): bool
    {
        return $this->setting->enabled;
    }

    /**
     * What is due from invoices on a day. Today also has what an earlier day left unpaid.
     *
     * @return list<array<string, mixed>>
     */
    public function on(CarbonImmutable $day): array
    {
        $rows = $this->byDay[$day->toDateString()] ?? [];
        if ($day->isSameDay($this->today)) {
            foreach ($this->byDay as $date => $earlier) {
                if ($date < $day->toDateString() && $date >= $this->today->subDays(self::OVERDUE_DAYS)->toDateString()) {
                    array_push($rows, ...array_filter($earlier, fn (array $r) => $r['cashout']?->status !== 'completed'));
                }
            }
        }

        return $rows;
    }

    /**
     * Vendors whose invoice usually comes on this weekday. Nobody on a day that
     * has passed: that one had its invoices or it did not.
     *
     * @return list<string>
     */
    public function expectedOn(CarbonImmutable $day): array
    {
        if ($day->lt($this->today)) {
            return [];
        }

        return $this->usual->filter(fn (VendorInvoiceDay $u) => isset($u->days[$day->format('l')]) && ! $this->setting->skips($u->vendor_name))
            ->pluck('vendor_name')->all();
    }

    /**
     * Every vendor with payment days, and the next one. Days a person set win.
     *
     * @return array{learnt_at: ?string, vendors: list<array<string, mixed>>}
     */
    public function schedule(): array
    {
        $order = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $row = fn (string $name, array $days, bool $set, ?array $counts): array => [
            'name' => $name,
            'days' => array_values(array_intersect($order, $days)),
            'set_by_hand' => $set,
            'seen' => $counts ? [array_sum(array_column($counts, 0)), array_sum(array_column($counts, 1))] : null,
            'next' => collect(range(0, 6))->map(fn (int $n) => $this->today->addDays($n))
                ->first(fn (CarbonImmutable $d) => in_array($d->format('l'), $days, true))?->toDateString(),
        ];

        $byHand = $this->vendors->filter(fn (Vendor $v) => $v->payment_days_list !== []);
        $setKeys = $byHand->mapWithKeys(fn (Vendor $v) => [VendorName::key($v->name) => true]);

        return [
            'learnt_at' => $this->setting->days_learnt_at?->toIso8601String(),
            'vendors' => $byHand->map(fn (Vendor $v) => $row($v->name, $v->payment_days_list, true, null))
                ->concat($this->usual->reject(fn (VendorInvoiceDay $u) => $setKeys->has(VendorName::key($u->vendor_name)))
                    ->map(fn (VendorInvoiceDay $u) => $row($u->vendor_name, array_keys($u->days), false, $u->days)))
                ->sortBy(fn (array $r) => mb_strtolower($r['name']))->values()->all(),
        ];
    }

    /**
     * The cashout that pays each invoice, by the reference on it. One typed a
     * minute ago counts, though no reading has tied the two together yet.
     *
     * @param  Collection<int, DmsInvoice>  $invoices
     * @return Collection<string, CodCashout>
     */
    private function cashouts(Collection $invoices): Collection
    {
        $wanted = $invoices->pluck('number')->flip();
        $found = collect();
        if ($wanted->isEmpty()) {
            return $found;
        }
        CodCashout::where('company_id', $this->company->id)->whereNotNull('reference_no')
            ->whereDateFrom('date', $invoices->min('issued_on')->subDays(60)->toDateString())
            ->orderByRaw("CASE WHEN status = 'cancelled' THEN 0 ELSE 1 END")->get()
            ->each(function (CodCashout $c) use ($found, $wanted) {
                foreach (InvoiceNumbers::in($c->reference_no) as $number) {
                    if ($wanted->has($number)) {
                        $found->put($number, $c);
                    }
                }
            });

        return $found;
    }
}
