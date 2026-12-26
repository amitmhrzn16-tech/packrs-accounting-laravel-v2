<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderSetting;
use App\Models\OnlinePayment;
use App\Models\Transaction;
use App\Services\OnlineOrders\OnlineOrderBooks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The Online Orders page: its switch, what was read, what to check, and the COD the courier owes. */
class OnlineOrderController extends Controller
{
    /** The most rows a list is sent. The totals still count everything. */
    private const LONGEST_LIST = 300;

    /** GET …/online-orders */
    public function index(Request $request, string $companyId): JsonResponse
    {
        Company::findOrFail($companyId);
        $setting = OnlineOrderSetting::for($companyId);
        $payments = $this->payments($setting, $companyId);
        $orders = OnlineOrder::where('company_id', $companyId)
            ->when($setting->start_from, fn ($q) => $q->where('ordered_on', '>=', $setting->start_from->toDateString()));
        $sum = fn (Builder $q, string $column) => ['count' => (clone $q)->count(), 'amount' => round((float) (clone $q)->sum($column), 2)];

        // The sheet speaks of a refund, and nobody has said how much.
        $refundOpen = fn () => (clone $payments)->whereNull('refund')->whereNull('covered_by')->whereHas('order', fn ($q) => $q->where('refund_noted', true));
        $toPay = fn () => (clone $payments)->where('refund', '>', 0)->whereNull('refund_paid_on');
        $paidBack = fn () => (clone $payments)->where('refund', '>', 0)->whereNotNull('refund_paid_on');
        $unsure = fn () => (clone $payments)->whereNotNull('online_order_id')->where('sure', false)->where('checked', false);
        $nobody = fn () => (clone $payments)->whereNull('online_order_id');
        // A day is left for the mail to come.
        $noMail = fn () => (clone $orders)->where('online', '>', 0)->where('ordered_on', '<', now()->subDay()->toDateString())
            ->whereNotIn('id', OnlinePayment::where('company_id', $companyId)->whereNotNull('online_order_id')->select('online_order_id'));
        $cod = fn (string $state) => (clone $orders)->where('cod', '>', 0)->where('cod_state', $state);

        $entered = Transaction::whereIn('id', (clone $payments)->whereNotNull('transaction_id')->select('transaction_id'))
            ->orWhereIn('id', (clone $payments)->whereNotNull('refund_transaction_id')->select('refund_transaction_id'));
        $enteredPayments = (clone $payments)->where(fn ($q) => $q->whereIn('transaction_id', Transaction::select('id'))->orWhereIn('refund_transaction_id', Transaction::select('id')));
        $open = fn () => (clone $payments)->whereNull('transaction_id')->whereNull('refund_transaction_id')->whereNull('covered_by');

        return response()->json([
            'settings' => $this->present($setting) + ($request->user()->administers($companyId) ? ['suggested' => $this->suggested($companyId)] : []),
            'payments' => $sum($payments, 'amount') + [
                'sure' => $sum((clone $payments)->whereNotNull('online_order_id')->where(fn ($q) => $q->where('sure', true)->orWhere('checked', true)), 'amount'),
                'likely' => $sum($unsure(), 'amount'),
                'nobody' => $sum($nobody(), 'amount'),
                'from_statement' => $sum((clone $payments)->whereNotNull('covered_by'), 'amount'),
                'entered' => ['count' => $enteredPayments->count(), 'amount' => $sum($entered, 'amount')['amount']],
                'to_enter' => $sum($open(), 'amount'),
                // Part of to_enter: it waits for a person's word on the refund.
                'waiting' => $sum($open()->whereIn('id', $refundOpen()->select('id')), 'amount'),
            ],
            'refunds' => [
                'open' => $sum($refundOpen(), 'amount'),
                'to_pay' => $sum($toPay(), 'refund'),
                'paid' => $sum($paidBack(), 'refund'),
                'list' => $refundOpen()->with('order')->orderByDesc('paid_at')->limit(self::LONGEST_LIST)->get()
                    ->concat($toPay()->with('order')->orderByDesc('paid_at')->limit(self::LONGEST_LIST)->get())
                    ->concat($paidBack()->with('order')->orderByDesc('refund_paid_on')->limit(self::LONGEST_LIST)->get())
                    ->map(fn ($p) => $this->payment($p)),
            ],
            'orders' => (clone $orders)->count(),
            'no_mail' => $sum($noMail(), 'online'),
            'cod' => [
                'owed' => $sum($cod('owed')->whereNull('cod_paid_at'), 'cod'),
                'paid' => $sum($cod('owed')->whereNotNull('cod_paid_at'), 'cod'),
                'on_the_way' => $sum($cod('on_the_way'), 'cod'),
                'returned' => $sum($cod('returned'), 'cod'),
                'not_courier' => $sum($cod('not_courier'), 'cod'),
            ],
            'check' => [
                'nobody' => $nobody()->orderByDesc('paid_at')->limit(self::LONGEST_LIST)->get()->map(fn ($p) => $this->payment($p)),
                'likely' => $unsure()->with('order')->orderByDesc('paid_at')->limit(self::LONGEST_LIST)->get()->map(fn ($p) => $this->payment($p)),
                'no_mail' => $noMail()->orderByDesc('ordered_on')->orderByDesc('sheet_row')->limit(self::LONGEST_LIST)->get()->map(fn (OnlineOrder $o) => [
                    'id' => $o->id, 'date' => $o->ordered_on->toDateString(), 'customer' => $o->customer, 'goods' => $o->goods, 'amount' => $o->online, 'where' => "{$o->tab}, row {$o->sheet_row}",
                ]),
            ],
            'invoices' => (clone $orders)->where('cod', '>', 0)->where('cod_state', 'owed')
                ->selectRaw('invoice_no, count(*) as orders, sum(cod) as cod, min(ordered_on) as first, max(ordered_on) as last, max(cod_paid_at) as paid_at, max(cod_paid_by) as paid_by, sum(case when cod_paid_at is null then 1 else 0 end) as waiting')
                ->groupBy('invoice_no')->orderByRaw('max(ordered_on) desc')->limit(self::LONGEST_LIST)->get()->map(fn ($i) => [
                    'number' => $i->invoice_no, 'orders' => (int) $i->orders, 'cod' => round((float) $i->cod, 2),
                    'first' => substr((string) $i->first, 0, 10), 'last' => substr((string) $i->last, 0, 10),
                    'paid' => (int) $i->waiting === 0, 'paid_by' => (int) $i->waiting === 0 ? $i->paid_by : null,
                ]),
        ]);
    }

    /** PUT …/online-orders/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $this->adminOnly($request, $companyId);
        $live = $request->input('mode') === 'live';
        $data = $request->validate([
            'mode' => ['required', Rule::in(OnlineOrderSetting::MODES)],
            'start_from' => [Rule::requiredIf($request->input('mode') !== 'off'), 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.now()->subYear()->toDateString()],
            'category_id' => [Rule::requiredIf($live), 'nullable', 'string', Rule::exists('categories', 'id')->where('company_id', $companyId)->where('type', 'income')],
            'payment_method' => [Rule::requiredIf($live), 'nullable', 'string', Rule::exists('payment_methods', 'key')->where('company_id', $companyId)],
        ]);

        $setting = OnlineOrderSetting::for($companyId);
        if ($live && ! $setting->last_read_at) {
            return response()->json(['message' => 'Start with practice, and look at what it reads first.'], 422);
        }
        $data = array_filter($data, fn ($v) => $v !== null);
        if (isset($data['start_from']) && $setting->start_from?->toDateString() !== $data['start_from']) {
            $setting->full_read_at = null;
        }
        $setting->fill($data + ['note' => null]);
        if ($live) {
            $setting->enabled_by = $request->user()->id;
        }
        $setting->save();

        return response()->json($this->present($setting));
    }

    /** POST …/online-orders/script: a new token, inside the script to paste. The old one stops working. */
    public function script(Request $request, string $companyId): JsonResponse
    {
        $this->adminOnly($request, $companyId);
        $sheet = $request->validate(['sheet' => ['required', 'string', 'max:300', 'regex:#^https://docs\.google\.com/spreadsheets/d/[A-Za-z0-9_-]{20,}#']],
            ['sheet.regex' => 'Paste the address of the Google Sheet.'])['sheet'];
        preg_match('#/d/([A-Za-z0-9_-]+)#', $sheet, $id);

        $token = 'oo_'.Str::random(48);
        $setting = OnlineOrderSetting::for($companyId);
        $setting->fill(['token_hash' => OnlineOrderSetting::hashToken($token)])->save();

        return response()->json(['script' => strtr((string) file_get_contents(resource_path('scripts/online-orders.gs')), [
            '__ADDRESS__' => route('online-orders.intake'), '__KEY__' => $token, '__SHEET__' => $id[1],
        ])], 201);
    }

    /** POST …/online-orders/accept-short: the sheet really is that much shorter. */
    public function acceptShort(Request $request, string $companyId): JsonResponse
    {
        $this->adminOnly($request, $companyId);
        $setting = OnlineOrderSetting::where('company_id', $companyId)->firstOrFail();
        $setting->update(['accept_short' => true]);

        return response()->json($this->present($setting));
    }

    /** POST …/online-orders/payments/{id}/right: a person says the likely customer is the right one. */
    public function right(string $companyId, string $id): JsonResponse
    {
        $payment = OnlinePayment::where('company_id', $companyId)->whereNotNull('online_order_id')->with('order')->findOrFail($id);
        $payment->update(['checked' => true]);
        app(OnlineOrderBooks::class)->reword($payment);

        return response()->json($this->payment($payment));
    }

    /** PUT …/online-orders/payments/{id}/refund: how much of it goes back to the customer. 0 is none. */
    public function refund(Request $request, string $companyId, string $id): JsonResponse
    {
        $payment = OnlinePayment::where('company_id', $companyId)->findOrFail($id);
        $refund = $request->validate(['refund' => ['required', 'numeric', 'min:0', 'max:'.$payment->amount, 'decimal:0,2']],
            ['refund.max' => 'That is more than the customer paid.'])['refund'];

        return response()->json($this->payment(app(OnlineOrderBooks::class)->setRefund($payment, (float) $refund, $request->user())));
    }

    /** PUT …/online-orders/payments/{id}/paid-back: the day the customer got it back, or null to undo. Pays nobody. */
    public function paidBack(Request $request, string $companyId, string $id): JsonResponse
    {
        $payment = OnlinePayment::where('company_id', $companyId)->findOrFail($id);
        $on = $request->validate(['on' => ['present', 'nullable', 'date_format:Y-m-d', 'before_or_equal:tomorrow', 'after_or_equal:'.$payment->paid_at->toDateString()]])['on'];

        return response()->json($this->payment(app(OnlineOrderBooks::class)->setPaidBack($payment, $on, $request->user())));
    }

    /** PUT …/online-orders/invoices/{number}: the courier paid this invoice, or take that back. Not an entry. */
    public function invoicePaid(Request $request, string $companyId, string $number): JsonResponse
    {
        $paid = $request->validate(['paid' => ['required', 'boolean']])['paid'];
        $orders = OnlineOrder::where('company_id', $companyId)->where('invoice_no', $number)->where('cod', '>', 0)->where('cod_state', 'owed');
        abort_unless((clone $orders)->exists(), 404);

        $paid
            ? $orders->whereNull('cod_paid_at')->update(['cod_paid_at' => now(), 'cod_paid_by' => 'person'])
            // What the courier's cash-out settled is not a person's to undo here.
            : $orders->where('cod_paid_by', 'person')->update(['cod_paid_at' => null, 'cod_paid_by' => null]);

        return response()->json(['number' => $number, 'paid' => $paid]);
    }

    private function adminOnly(Request $request, string $companyId): void
    {
        Company::findOrFail($companyId);
        abort_unless($request->user()->administers($companyId), 403, 'Only an admin can change this.');
    }

    private function payments(OnlineOrderSetting $setting, string $companyId): Builder
    {
        return OnlinePayment::where('company_id', $companyId)
            ->when($setting->start_from, fn ($q) => $q->where('paid_at', '>=', $setting->start_from->startOfDay()));
    }

    /** What this company's Fonepay sales are entered as today. */
    private function suggested(string $companyId): array
    {
        $usual = Transaction::where('company_id', $companyId)->where('type', 'income')->where('particulars', 'like', '%fonepay%')
            ->selectRaw('category_id, payment_method, count(*) as n')->groupBy('category_id', 'payment_method')->orderByDesc('n')->first();

        return ['category_id' => $usual?->category_id, 'payment_method' => $usual?->payment_method, 'start_from' => Carbon::now()->startOfMonth()->toDateString()];
    }

    /** @return array<string, mixed> */
    private function payment(OnlinePayment $p): array
    {
        return [
            'id' => $p->id, 'paid_at' => $p->paid_at->format('Y-m-d\TH:i:s'), 'amount' => $p->amount, 'remark' => $p->remark,
            'customer' => $p->order?->customer, 'goods' => $p->order?->goods, 'where' => $p->order ? "{$p->order->tab}, row {$p->order->sheet_row}" : null,
            'refund' => $p->refund, 'refund_hint' => $p->order?->refund_hint, 'refund_paid_on' => $p->refund_paid_on?->toDateString(),
            // Approved before the refund was known: the sale stays whole.
            'sale_whole' => $p->refund > 0 && $p->transaction_id !== null && $p->refund_transaction_id === null,
        ];
    }

    /** @return array<string, mixed> */
    private function present(OnlineOrderSetting $s): array
    {
        return [
            'mode' => $s->mode, 'start_from' => $s->start_from?->toDateString(), 'category_id' => $s->category_id, 'payment_method' => $s->payment_method,
            'connected' => $s->token_hash !== null, 'last_read_at' => $s->last_read_at?->toIso8601String(),
            'note' => $s->note, 'can_accept_short' => str_contains((string) $s->note, 'far fewer') && ! $s->accept_short,
        ];
    }
}
