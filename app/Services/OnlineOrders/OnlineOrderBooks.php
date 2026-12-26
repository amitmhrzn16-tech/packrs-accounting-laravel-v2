<?php

namespace App\Services\OnlineOrders;

use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderSetting;
use App\Models\OnlinePayment;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Takes in a shop's order sheet and Fonepay mails, and keeps its books in step.
 *
 * Practice: orders and payments are kept and matched, and nothing is entered.
 * Live: each payment becomes one income entry, pending, with the customer and
 * the goods. An entry somebody approved, changed or deleted is never touched.
 *
 * A payment whose order speaks of a refund waits until a person says how much
 * goes back. That part is an entry of its own and not a sale, and paying it
 * back is a third.
 *
 * COD is kept here and not in the books: it becomes income when the courier
 * pays, by the cash-out or the bank line, as it does today.
 */
class OnlineOrderBooks
{
    public const SOURCE = 'online_order';

    /** Beside the sales: what customers get back, coming in and going out. */
    public const HELD = 'Customer money to pay back';

    public const PAID_BACK = 'Paid back to customers';

    /** The sheet is usually filled in within the hour. Until then a payment waits for its customer. */
    private const WAIT_MINUTES = 60;

    public function __construct(private readonly BankLumps $lumps) {}

    /**
     * @param  list<array{name: string, values: list<list<mixed>>}>  $tabs
     * @param  list<array<string, string>>  $mails
     * @return array{orders: int, payments: int, unread_mails: int, entered: int, note: ?string}
     */
    public function take(OnlineOrderSetting $setting, array $tabs, array $mails, bool $everything): array
    {
        return DB::transaction(function () use ($setting, $tabs, $mails, $everything) {
            $company = Company::whereKey($setting->company_id)->lockForUpdate()->firstOrFail();
            $setting->refresh();
            $now = CarbonImmutable::now($zone = $company->timezone ?: 'Asia/Kathmandu');

            $payments = array_map(fn ($m) => FonepayMail::read($m, $zone), $mails);
            $unread = count($payments) - count($payments = array_filter($payments));
            $this->keepPayments($company->id, $payments);

            $short = null;
            $orders = 0;
            foreach ($tabs as $tab) {
                $rows = SheetRows::read($tab['values'], $now, $tab['name']);
                if ($setting->start_from) {
                    $first = $setting->start_from->subDays(2)->toDateString();
                    $rows = array_values(array_filter($rows, fn ($r) => $r['ordered_on'] === null || $r['ordered_on'] >= $first));
                }
                if ($this->keepOrders($company->id, $tab['name'], $rows, $setting->accept_short)) {
                    $orders += count($rows);
                } else {
                    $short = "The tab {$tab['name']} came back with far fewer orders than before, so its orders were left as they were.";
                }
            }

            $this->settleCod($company->id);
            $this->match($setting);
            $entered = $setting->mode === 'live' ? $this->enter($setting, $now) : 0;

            $setting->fill([
                'last_read_at' => now(),
                'accept_short' => $short !== null && $setting->accept_short,
                'note' => $short ?? ($unread > 0 ? "{$unread} Fonepay mails could not be read, so their payments are not here." : null),
            ]);
            if ($everything && $short === null) {
                $setting->full_read_at ??= now();
            }
            $setting->save();

            return ['orders' => $orders, 'payments' => count($payments), 'unread_mails' => $unread, 'entered' => $entered, 'note' => $setting->note];
        });
    }

    /** @param array<array{reference: string}> $payments */
    private function keepPayments(string $companyId, array $payments): void
    {
        $payments = collect($payments)->keyBy('reference');
        $known = collect();
        foreach ($payments->keys()->chunk(500) as $some) {
            $known = $known->merge(OnlinePayment::where('company_id', $companyId)->whereIn('reference', $some)->pluck('reference'));
        }
        foreach ($payments->except($known->all()) as $payment) {
            OnlinePayment::create($payment + ['company_id' => $companyId]);
        }
    }

    /** False when the tab looks cut short, and then nothing is changed. */
    private function keepOrders(string $companyId, string $tab, array $rows, bool $acceptShort): bool
    {
        $known = OnlineOrder::where('company_id', $companyId)->where('tab', $tab)->get()->keyBy('order_key');
        $rows = collect($rows)->keyBy('order_key');
        $gone = $known->diffKeys($rows)->whereNull('cod_paid_at');
        if (! $acceptShort && $gone->count() > max(3, $known->count() / 20)) {
            return false;
        }

        // A corrected phone or date makes a new order, so the old one goes and its COD never counts twice.
        OnlineOrder::whereIn('id', $gone->pluck('id'))->delete();
        foreach ($rows as $key => $row) {
            // Paid COD keeps its amount and invoice: the money has been counted.
            $order = $known[$key] ?? new OnlineOrder(['company_id' => $companyId, 'tab' => $tab]);
            $order->fill($order->cod_paid_at ? array_diff_key($row, array_flip(['cod', 'cod_state', 'invoice_no'])) : $row)->save();
        }

        return true;
    }

    /** The courier's own cash-out carries the invoice the sheet names. Paid there is paid here. */
    private function settleCod(string $companyId): void
    {
        $open = OnlineOrder::where('company_id', $companyId)->where('cod_state', 'owed')->whereNull('cod_paid_at')
            ->whereNotNull('invoice_no')->distinct()->pluck('invoice_no');
        $paid = CodCashout::where('company_id', $companyId)->where('status', 'completed')->whereIn('reference_no', $open)->pluck('reference_no');
        OnlineOrder::where('company_id', $companyId)->where('cod_state', 'owed')->whereNull('cod_paid_at')
            ->whereIn('invoice_no', $paid)->update(['cod_paid_at' => now(), 'cod_paid_by' => 'cashout']);
    }

    private function match(OnlineOrderSetting $setting): void
    {
        $payments = $this->payments($setting);
        // Settled ones keep their customer: an exact number, a person's word, or an approved entry.
        $approved = Transaction::whereIn('id', $payments->pluck('transaction_id')->filter())->where('status', '!=', 'pending')->pluck('id')->flip();
        $fixed = fn (OnlinePayment $p) => $p->online_order_id && ($p->sure || $p->checked || $approved->has($p->transaction_id));
        $taken = $payments->filter($fixed)->pluck('online_order_id')->flip();

        $orders = OnlineOrder::where('company_id', $setting->company_id)->where('online', '>', 0)->whereNotNull('ordered_on')
            ->when($setting->start_from, fn ($q) => $q->where('ordered_on', '>=', $setting->start_from->subDay()->toDateString()))
            ->get()->reject(fn (OnlineOrder $o) => $taken->has($o->id))
            ->sortBy(fn (OnlineOrder $o) => [$this->tabMonth($o->tab), $o->sheet_row])->values();
        $open = $payments->reject($fixed)->values();

        $found = PaymentMatcher::match(
            $open->map(fn (OnlinePayment $p) => ['id' => $p->id, 'paid_at' => $p->paid_at->toDateTimeString(), 'amount' => $p->amount,
                'payer' => $p->payer, 'remark' => $p->remark])->all(),
            $orders->map(fn (OnlineOrder $o) => ['id' => $o->id, 'ordered_on' => $o->ordered_on->toDateString(), 'online' => $o->online,
                'customer' => $o->customer, 'phone_ends' => $o->phone_ends ?? []])->all(),
        );
        foreach ($open as $p) {
            $p->fill(['online_order_id' => $found[$p->id]['order'] ?? null, 'sure' => $found[$p->id]['sure'] ?? false])->save();
        }
    }

    private function enter(OnlineOrderSetting $setting, CarbonImmutable $now): int
    {
        $by = User::findOrFail($setting->enabled_by);
        $payments = $this->payments($setting);
        $payments->load('order');
        $this->lumps->coverWhatIsEntered($setting->company_id, $payments);

        $entries = Transaction::whereIn('id', $payments->pluck('transaction_id')->filter())->get()->keyBy('id');
        $new = $payments->filter(fn (OnlinePayment $p) => ! $p->entryIds() && ! $p->covered_by);
        $typed = $this->alreadyTyped($setting->company_id, $new->pluck('reference'));
        $waitUntil = $now->subMinutes(self::WAIT_MINUTES)->format('Y-m-d H:i:s');
        $entered = 0;
        foreach ($payments as $p) {
            if ($p->covered_by || $p->entryIds()) {
                if ($p->transaction_id) {
                    $this->reword($p, $entries[$p->transaction_id] ?? null);
                }
                $this->enterPaidBack($setting, $p, $by);

                continue;
            }
            if ($existing = $typed[$p->reference] ?? null) {
                $p->update(['transaction_id' => $existing]);

                continue;
            }
            if (! $p->online_order_id && $p->paid_at->format('Y-m-d H:i:s') > $waitUntil) {
                continue;
            }
            // How much of it is a sale is a person's to say.
            if ($p->refundOpen()) {
                continue;
            }
            $this->enterSale($setting, $p, $by);
            $this->enterHeld($setting, $p, $by);
            $this->enterPaidBack($setting, $p, $by);
            $entered++;
        }
        $this->lumps->matchLines($setting->company_id, $by);

        return $entered;
    }

    /**
     * A person says how much of a payment goes back to the customer, 0 for none.
     *
     * An entry made before is corrected while it is pending and on no bank line.
     * After that the sale stays whole, and paying back is the only entry.
     */
    public function setRefund(OnlinePayment $payment, float $refund, User $by): OnlinePayment
    {
        return DB::transaction(function () use ($payment, $refund, $by) {
            Company::whereKey($payment->company_id)->lockForUpdate()->first();
            $p = OnlinePayment::whereKey($payment->id)->with('order')->lockForUpdate()->firstOrFail();
            abort_if($p->refund_paid_on !== null, 422, 'It is marked as paid back. Undo that first.');
            $setting = OnlineOrderSetting::for($p->company_id);
            $mine = Transaction::whereIn('id', $p->entryIds())->get();
            $free = $setting->mode === 'live' && $mine->isNotEmpty() && $mine->count() === count($p->entryIds())
                && $mine->every(fn (Transaction $t) => $t->status === 'pending' && $t->source === self::SOURCE)
                && abs((float) $mine->sum('amount') - $p->amount) < .01
                && ! DB::table('bank_match_entries')->where('entry_type', 'income')->whereIn('entry_id', $p->entryIds())->exists();

            abort_if($p->refund_transaction_id && ! $free, 422, 'Its entries are approved or matched to the bank, so change them in Income.');
            $p->fill(['refund' => $refund, 'refund_by' => $by->id, 'checked' => $p->online_order_id !== null])->save();
            if ($free) {
                $this->resize($p->transaction_id, $p->amount - $refund, fn () => $this->enterSale($setting, $p, $by), fn () => $p->update(['transaction_id' => null]));
                $this->resize($p->refund_transaction_id, $refund, fn () => $this->enterHeld($setting, $p, $by), fn () => $p->update(['refund_transaction_id' => null]));
                $this->reword($p);
            }

            return $p;
        });
    }

    /** The customer got it back on that day, or take that back. */
    public function setPaidBack(OnlinePayment $payment, ?string $on, User $by): OnlinePayment
    {
        return DB::transaction(function () use ($payment, $on, $by) {
            Company::whereKey($payment->company_id)->lockForUpdate()->first();
            $p = OnlinePayment::whereKey($payment->id)->with('order')->lockForUpdate()->firstOrFail();
            abort_unless($p->refund > 0, 422, 'Say first how much goes back.');
            if ($entry = $p->refund_paid_transaction_id ? Transaction::find($p->refund_paid_transaction_id) : null) {
                $matched = DB::table('bank_match_entries')->where('entry_type', 'expense')->where('entry_id', $entry->id)->exists();
                abort_if($entry->status !== 'pending' || $matched, 422, 'Its entry in Expenses is approved or matched to the bank, so change it there.');
                if ($on === null) {
                    $entry->delete();
                } else {
                    $entry->update(['date' => $on]);
                }
            }
            $p->update(['refund_paid_on' => $on] + ($on === null ? ['refund_paid_transaction_id' => null] : []));
            $setting = OnlineOrderSetting::for($p->company_id);
            if ($setting->mode === 'live') {
                $this->enterPaidBack($setting, $p, $by);
            }

            return $p;
        });
    }

    private function resize(?string $id, float $amount, \Closure $make, \Closure $forget): void
    {
        if ($id === null) {
            $make();
        } elseif ($amount > 0) {
            Transaction::findOrFail($id)->update(['amount' => $amount]);
        } else {
            Transaction::findOrFail($id)->delete();
            $forget();
        }
    }

    private function enterSale(OnlineOrderSetting $setting, OnlinePayment $p, User $by): void
    {
        $amount = round($p->amount - ($p->refund ?? 0), 2);
        if ($amount > 0) {
            $p->update(['transaction_id' => $this->entry($setting, $p, $by, ['type' => 'income', 'amount' => $amount, 'category_id' => $setting->category_id,
                'date' => $p->paid_at->toDateString(), 'particulars' => $this->words($p), 'reference_no' => $p->reference])->id]);
        }
    }

    private function enterHeld(OnlineOrderSetting $setting, OnlinePayment $p, User $by): void
    {
        if ($p->refund > 0) {
            $p->update(['refund_transaction_id' => $this->entry($setting, $p, $by, ['type' => 'income', 'amount' => $p->refund,
                'category_id' => Category::named($p->company_id, self::HELD, 'income')->id, 'date' => $p->paid_at->toDateString(),
                'particulars' => 'To pay back to '.$this->who($p).', not a sale', 'reference_no' => "{$p->reference}-R"])->id]);
        }
    }

    /** Once, and only when the money itself is in the books. */
    private function enterPaidBack(OnlineOrderSetting $setting, OnlinePayment $p, User $by): void
    {
        if ($p->refund > 0 && $p->refund_paid_on && ! $p->refund_paid_transaction_id
            && ($p->covered_by || Transaction::whereIn('id', $p->entryIds())->exists())) {
            $p->update(['refund_paid_transaction_id' => $this->entry($setting, $p, $by, ['type' => 'expense', 'amount' => $p->refund,
                'category_id' => Category::named($p->company_id, self::PAID_BACK, 'expense')->id, 'date' => $p->refund_paid_on->toDateString(),
                'particulars' => 'Paid back to '.$this->who($p), 'reference_no' => "{$p->reference}-P"])->id]);
        }
    }

    /** @param array<string, mixed> $what */
    private function entry(OnlineOrderSetting $setting, OnlinePayment $p, User $by, array $what): Transaction
    {
        return Transaction::create($what + ['company_id' => $p->company_id, 'payment_method' => $setting->payment_method, 'created_by_id' => $by->id,
            'source' => self::SOURCE, 'source_id' => $p->id, 'status' => 'pending']);
    }

    private function who(OnlinePayment $p): string
    {
        return $p->order?->customer ?: 'a customer';
    }

    /** Says the customer again. Only our own words, still pending: what a person wrote over them stays. */
    public function reword(OnlinePayment $payment, ?Transaction $entry = null): void
    {
        $entry ??= $payment->transaction_id ? Transaction::find($payment->transaction_id) : null;
        $words = $this->words($payment);
        if ($entry && $entry->status === 'pending' && $entry->source === self::SOURCE
            && $entry->particulars !== $words && str_starts_with((string) $entry->particulars, 'Online sale: ')) {
            $entry->update(['particulars' => $words]);
        }
    }

    /** @return Collection<int, OnlinePayment> by time */
    private function payments(OnlineOrderSetting $setting): Collection
    {
        return OnlinePayment::where('company_id', $setting->company_id)
            ->when($setting->start_from, fn ($q) => $q->where('paid_at', '>=', $setting->start_from->startOfDay()))
            ->orderBy('paid_at')->orderBy('reference')->get();
    }

    /** Entries somebody made by hand with the same Fonepay reference. @return array<string, string> */
    private function alreadyTyped(string $companyId, Collection $references): array
    {
        return $references->chunk(500)->flatMap(fn ($some) => Transaction::where('company_id', $companyId)->where('type', 'income')
            ->whereIn('reference_no', $some)->pluck('id', 'reference_no'))->all();
    }

    private function words(OnlinePayment $p): string
    {
        if (! $o = $p->order) {
            return 'Online sale: customer not found. Customer wrote: '.($p->remark === '' ? 'nothing' : $p->remark);
        }

        return "Online sale: {$o->customer}".($p->sure || $p->checked ? '' : ' (likely, please check)').($o->goods === '' ? '' : ", {$o->goods}")
            .($o->cod > 0 ? '. COD on the same order: '.number_format($o->cod) : '');
    }

    /** "dec 2026" and "october 2026" in the order of the year. */
    private function tabMonth(string $tab): string
    {
        $time = strtotime("1 {$tab}");

        return $time ? date('Y-m', $time) : $tab;
    }
}
