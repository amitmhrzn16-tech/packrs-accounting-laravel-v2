<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashoutInvoiceSetting;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DailyCashPayment;
use App\Models\DmsInvoice;
use App\Models\PaymentMethod;
use App\Models\ScheduledPayment;
use App\Models\Transaction;
use App\Models\Vendor;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\Invoices\InvoiceLookup;
use App\Services\Dms\Invoices\InvoiceNumbers;
use App\Services\Dms\Invoices\PaymentsDue;
use App\Services\Dms\Invoices\VendorHolds;
use App\Services\Dms\VendorName;
use App\Services\MarketingCodSync;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use App\Services\Vendors\CashoutMirror;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CodCashoutController extends Controller
{
    /** Weekday names as `vendors.payment_days` stores them. */
    private const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /**
     * Why each settlement did or didn't reach its vendor's books.
     *
     * Seven guards in CashoutMirror all end the same way — nothing written, no
     * reason given — so "the vendor's income isn't showing" was a question only
     * answerable by reading the code. It is answerable from the data, so the
     * app should answer it.
     */
    /**
     * What of these settlements has actually reached this company's books.
     *
     * The page shows what the courier charged; the Expenses page shows what
     * posted. They are different questions and the answers differ for reasons
     * nobody could see: a pending settlement has charged nothing yet, and a
     * receipt the vendor already approved is not rewritten when the courier
     * revises it. Left to inference, a gap between two big numbers reads as
     * lost money.
     *
     * Totals rather than per-row: a mirrored copy is keyed on the courier's
     * invoice number, so once the courier has one there is no way back from the
     * copy to the ledger rows, which carry the courier's cashout id.
     */
    public function ledgerReconciliation(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);

        $range = fn ($q, string $column = 'date') => $q
            ->when($validated['start_date'] ?? null, fn ($q, $d) => $q->whereDateFrom($column, $d))
            ->when($validated['end_date'] ?? null, fn ($q, $d) => $q->where($column, '<=', $d));

        $cashouts = $range(CodCashout::where('company_id', $companyId))->get();

        $charge = fn (CodCashout $c) => (float) $c->commission
            + (float) $c->inside_valley_charges
            + (float) $c->outside_valley_charges
            + (float) $c->banking_charges
            + (float) $c->cancellation_charges
            + (float) $c->additional_charges;

        $completed = $cashouts->where('status', 'completed');
        $waiting = $cashouts->filter(fn ($c) => ! in_array($c->status, ['completed', 'cancelled'], true));

        $posted = fn (string $type) => (float) $range(
            Transaction::where('company_id', $companyId)
                ->where('source', 'courier_cashout')
                ->where('type', $type)
        )->sum('amount');

        $chargesCompleted = round($completed->sum($charge), 2);
        $postedExpense = round($posted('expense'), 2);

        return response()->json([
            'charges' => [
                'all' => round($cashouts->sum($charge), 2),
                'completed' => $chargesCompleted,
                'not_settled_yet' => round($waiting->sum($charge), 2),
            ],
            'counts' => [
                'all' => $cashouts->count(),
                'completed' => $completed->count(),
                'not_settled_yet' => $waiting->count(),
            ],
            'posted' => [
                'expense' => $postedExpense,
                'income' => round($posted('income'), 2),
            ],
            // Anything left here is the part worth asking about: settled
            // charges that never became an expense.
            'unexplained' => round($chargesCompleted - $postedExpense, 2),
        ]);
    }

    public function mirrorStatus(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'only_problems' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'between:1,500'],
        ]);

        $mirror = app(CashoutMirror::class);

        $rows = CodCashout::where('company_id', $companyId)
            ->orderByDesc('date')
            ->limit($validated['limit'] ?? 100)
            ->get()
            ->map(function (CodCashout $cashout) use ($mirror) {
                $verdict = $mirror->explain($cashout);

                return [
                    'id' => $cashout->id,
                    'date' => $cashout->date?->toDateString(),
                    'vendor_name' => $cashout->vendor_name,
                    'reference_no' => $cashout->reference_no,
                    'status' => $cashout->status,
                    'collection_amount' => (float) $cashout->collection_amount,
                    'total_cod_payment' => (float) $cashout->total_cod_payment,
                    'portal' => $verdict['portal'],
                    'mirrored' => $verdict['mirrored'],
                    'reason' => $verdict['reason'],
                ];
            });

        if ($validated['only_problems'] ?? false) {
            $rows = $rows->reject(fn (array $r) => $r['mirrored'] && $r['reason'] === 'Posted.')->values();
        }

        return response()->json([
            'data' => $rows->values(),
            'summary' => [
                'checked' => $rows->count(),
                'posted' => $rows->where('mirrored', true)->count(),
                'not_posted' => $rows->where('mirrored', false)->count(),
                // The reasons, counted — the shape of the problem in one line.
                'reasons' => $rows->groupBy('reason')->map->count(),
            ],
        ]);
    }

    /**
     * Who is due to be paid on a given day.
     *
     * Where cashouts come from the DMS, its invoices say it: a payment is due
     * the day its invoice is made, and a vendor's usual invoice days say when
     * the next one is expected (see PaymentsDue).
     *
     * Two more things schedule a vendor payment and neither knew about the other:
     * `vendors.payment_days` is a recurring weekly arrangement ("we pay them
     * Sundays and Wednesdays"), and `scheduled_payments` is a dated instalment
     * with its own amount. Both had to be read by hand off different screens,
     * so "who am I paying today" was a question the system could answer and
     * never did.
     *
     * Returns the day's list plus a count for each of the surrounding seven
     * days, so the page can show a week strip and let somebody look ahead
     * without a request per day.
     */
    public function paymentCalendar(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $company = Company::findOrFail($companyId);
        // The company's own day. The server's is still yesterday's until 5:45 AM in Kathmandu.
        $today = $company->today()->toImmutable();
        $date = isset($validated['date'])
            ? CarbonImmutable::parse($validated['date'], $today->getTimezone())->startOfDay()
            : $today;

        // Read once. The lists are short and the exact match happens in PHP,
        // so this stays portable rather than leaning on FIND_IN_SET.
        $vendors = Vendor::where('company_id', $companyId)->get();
        $scheduled = ScheduledPayment::where('company_id', $companyId)
            ->where('status', 'active')
            ->with('vendor:id,name,phone,payment_days')
            ->get();
        $invoices = (new PaymentsDue($company, $vendors, app(CashoutsFromInvoices::class)))->load($date, $date->addDays(6));

        return response()->json([
            'date' => $date->toDateString(),
            'weekday' => $date->format('l'),
            'is_today' => $date->isSameDay($today),
            'data' => $this->dueOn($date, $vendors, $scheduled, $invoices, $companyId),
            // Seven days from the selected one, so the strip reads as a week
            // starting where the operator is looking rather than on a Sunday
            // they have already passed.
            'week' => collect(range(0, 6))->map(function (int $offset) use ($date, $vendors, $scheduled, $invoices, $companyId) {
                $day = $date->addDays($offset);

                return [
                    'date' => $day->toDateString(),
                    'weekday' => $day->format('D'),
                    'count' => count($this->dueOn($day, $vendors, $scheduled, $invoices, $companyId)),
                ];
            })->all(),
            'from_invoices' => $invoices->needsInvoice(),
            'invoice_required' => InvoiceLookup::required($companyId),
            'schedule' => $invoices->schedule(),
        ]);
    }

    /**
     * @param  Collection<int, Vendor>  $vendors
     * @param  Collection<int, ScheduledPayment>  $scheduled
     * @return array<int, array<string, mixed>>
     */
    private function dueOn(CarbonImmutable $date, Collection $vendors, Collection $scheduled, PaymentsDue $invoices, string $companyId): array
    {
        $weekday = $date->format('l');
        $byName = $vendors->keyBy(fn (Vendor $v) => VendorName::key($v->name));
        $due = [];
        $row = fn (string $name, ?Vendor $vendor, string $reason, bool $expected): array => [
            'vendor_id' => $vendor?->id,
            'name' => $name,
            'phone' => $vendor?->phone,
            'reasons' => [$reason],
            'scheduled_amount' => null,
            'payment_method' => null,
            // Its day has come, or will, and its invoice has not.
            'expected' => $expected,
            'invoice_numbers' => [],
            'cashout_id' => null,
            'due_on' => $date->toDateString(),
        ];

        // Made in the DMS: a payment with an amount.
        $ofInvoices = [];
        foreach ($invoices->on($date) as $i) {
            $key = VendorName::key($i['name']);
            $ofInvoices[$key] = true;
            $late = $i['due_on'] < $date->toDateString();
            $reason = 'Invoice '.implode(' and ', $i['numbers']).($late ? ', due '.CarbonImmutable::parse($i['due_on'])->format('j M') : '');
            $due[$i['due_on'].$i['numbers'][0]] = [
                'scheduled_amount' => $i['amount'],
                'invoice_numbers' => $i['numbers'],
                'cashout_id' => $i['cashout']?->id,
                'payment_method' => $i['cashout']?->payment_method,
                'due_on' => $i['due_on'],
                'paid_today' => $i['cashout']?->status === 'completed',
                'cashout_status' => $i['cashout']?->status,
                'paid_amount' => $i['cashout'] ? $i['amount'] : null,
            ] + $row($i['name'], $byName->get($key), $reason, false);
        }

        // The usual days. An invoice of the day takes the place of its vendor's.
        foreach ($vendors as $vendor) {
            $key = VendorName::key($vendor->name);
            if ($vendor->is_active && in_array($weekday, $vendor->payment_days_list, true) && ! isset($ofInvoices[$key])) {
                $due[$key] = $row($vendor->name, $vendor, 'Every '.$weekday, $invoices->needsInvoice());
            }
        }
        foreach ($invoices->expectedOn($date) as $name) {
            $key = VendorName::key($name);
            $vendor = $byName->get($key);
            // Days a person set are the ones that count, and a closed shop has none.
            if (isset($ofInvoices[$key]) || ($vendor && (! $vendor->is_active || $vendor->payment_days_list !== []))) {
                continue;
            }
            $due[$key] = $row($name, $vendor, 'Usually invoiced on '.$weekday.'s', true);
        }

        foreach ($scheduled as $payment) {
            if (! $payment->next_run_date || $payment->next_run_date->toDateString() !== $date->toDateString()) {
                continue;
            }

            $vendor = $payment->vendor;
            $key = $vendor ? VendorName::key($vendor->name) : $payment->vendor_id;
            $reason = trim(($payment->frequency ? ucfirst($payment->frequency) : 'Scheduled')
                .($payment->description ? " · {$payment->description}" : ''));

            if (isset($due[$key])) {
                // Both arrangements land on the same day — say so once, with
                // both reasons, rather than listing the vendor twice.
                $due[$key]['reasons'][] = $reason;
            } else {
                $due[$key] = $row($vendor?->name ?? 'Unknown vendor', $vendor, $reason, false);
            }
            $due[$key]['expected'] = false;
            $due[$key]['scheduled_amount'] = round((float) $payment->amount, 2);
            $due[$key]['payment_method'] = $payment->payment_method;
        }

        if ($due === []) {
            return [];
        }

        // Whether the payment already went out. Without it the list reads as a
        // to-do that never shrinks, and somebody pays a vendor twice.
        $paid = CodCashout::where('company_id', $companyId)
            ->whereDateFrom('date', $date->toDateString())
            ->whereDateUpTo('date', $date->toDateString())
            ->get(['vendor_name', 'status', 'total_cod_payment', 'cashout_amount']);

        foreach ($due as $id => $r) {
            if ($r['invoice_numbers'] !== []) {
                continue;
            }
            $match = $paid->first(
                fn (CodCashout $c) => mb_strtolower(trim((string) $c->vendor_name)) === mb_strtolower(trim((string) $r['name']))
            );

            $due[$id]['paid_today'] = $match !== null && $match->status === 'completed';
            $due[$id]['cashout_status'] = $match?->status;
            $due[$id]['paid_amount'] = $match
                ? round((float) ($match->total_cod_payment ?: $match->cashout_amount), 2)
                : null;
        }

        // Payments first and the oldest on top, then what is only expected.
        return collect($due)->sortBy([['expected', 'asc'], ['due_on', 'asc'], ['name', 'asc']])->values()->all();
    }

    /**
     * Per-method COD flow snapshot — collected via riders vs. paid out
     * to vendors vs. still pending. Surfaces the gap between what's
     * sitting in the company's pots as undeposited COD receivable and
     * what's been cleared, broken down by the method the customer paid
     * into. Powers the dashboard COD widget.
     *
     * Optional `start_date` / `end_date` (Y-m-d) trim by cashout date
     * AND collection date.
     */
    public function flow(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);

        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        // Collected — approved collections only, since pending / rejected
        // daily_cash entries haven't actually moved cash into a method bucket
        // yet. Riders' and NCM's both: NCM's transfers land in the bank as
        // "COD collection", and leaving them out showed the bank paying
        // vendors month after month out of nothing collected.
        $collectedRows = DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->whereIn('category', DailyCashPayment::COD_IN_CATEGORIES)
            ->where('status', 'approved')
            ->when($start, fn ($q) => $q->whereDateFrom('date', $start))
            ->when($end, fn ($q) => $q->whereDateUpTo('date', $end))
            ->select('payment_method', DB::raw('SUM(amount) as total'))
            ->groupBy('payment_method')
            ->get();

        // Top-level method on each row only covers single-method submissions.
        // Mixed submissions store the per-method split in the `lines` JSON.
        $linesRows = DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->whereIn('category', DailyCashPayment::COD_IN_CATEGORIES)
            ->where('status', 'approved')
            ->whereNotNull('lines')
            ->when($start, fn ($q) => $q->whereDateFrom('date', $start))
            ->when($end, fn ($q) => $q->whereDateUpTo('date', $end))
            ->select('lines', 'payment_method', 'amount')
            ->get();

        $collectedByMethod = [];
        foreach ($collectedRows as $r) {
            $collectedByMethod[$r->payment_method] = (float) $r->total;
        }
        // For mixed rows the top-level payment_method = 'mixed', amount = total.
        // Subtract that catch-all and re-add per the per-method `lines` split.
        foreach ($linesRows as $r) {
            if ($r->payment_method !== 'mixed') {
                continue;
            }
            $collectedByMethod['mixed'] = ($collectedByMethod['mixed'] ?? 0) - (float) $r->amount;
            $lines = is_string($r->lines) ? (json_decode($r->lines, true) ?: []) : [];
            foreach ($lines as $l) {
                $key = (string) ($l['payment_method'] ?? '');
                $amt = (float) ($l['amount'] ?? 0);
                if ($key === '' || $amt <= 0) {
                    continue;
                }
                $collectedByMethod[$key] = ($collectedByMethod[$key] ?? 0) + $amt;
            }
        }
        unset($collectedByMethod['mixed']);

        // Split cashouts (payment_method='mixed') carry their per-method
        // breakdown in payment_lines, so decompose those instead of bucketing
        // everything under 'mixed'. Single-method rows use their top-level
        // method + cashout_amount.
        $cashoutRows = DB::table('cod_cashouts')
            ->where('company_id', $companyId)
            ->whereIn('status', ['pending', 'completed'])
            ->when($start, fn ($q) => $q->whereDateFrom('date', $start))
            ->when($end, fn ($q) => $q->whereDateUpTo('date', $end))
            ->select('payment_method', 'payment_lines', 'status', 'cashout_amount')
            ->get();

        $paidByMethod = [];
        $pendingByMethod = [];
        foreach ($cashoutRows as $r) {
            $bucket = $r->status === 'completed' ? 'paid' : 'pending';
            $lines = is_string($r->payment_lines) ? (json_decode($r->payment_lines, true) ?: []) : [];

            $contributions = [];
            if (! empty($lines)) {
                foreach ($lines as $l) {
                    $key = (string) ($l['payment_method'] ?? '');
                    $amt = (float) ($l['amount'] ?? 0);
                    if ($key === '' || $amt <= 0) {
                        continue;
                    }
                    $contributions[$key] = ($contributions[$key] ?? 0) + $amt;
                }
            } else {
                $key = (string) ($r->payment_method ?? '');
                if ($key !== '') {
                    $contributions[$key] = (float) $r->cashout_amount;
                }
            }

            foreach ($contributions as $key => $amt) {
                if ($bucket === 'paid') {
                    $paidByMethod[$key] = ($paidByMethod[$key] ?? 0) + $amt;
                } else {
                    $pendingByMethod[$key] = ($pendingByMethod[$key] ?? 0) + $amt;
                }
            }
        }

        $methods = PaymentMethod::where('company_id', $companyId)->get(['key', 'label']);
        $labelByKey = [];
        foreach ($methods as $m) {
            $labelByKey[$m->key] = $m->label;
        }

        $allKeys = array_unique(array_merge(
            array_keys($collectedByMethod),
            array_keys($paidByMethod),
            array_keys($pendingByMethod),
        ));

        $rows = [];
        foreach ($allKeys as $key) {
            $collected = $collectedByMethod[$key] ?? 0;
            $paid = $paidByMethod[$key] ?? 0;
            $pending = $pendingByMethod[$key] ?? 0;
            $rows[] = [
                'payment_method' => $key,
                'label' => $labelByKey[$key] ?? ucfirst(str_replace('_', ' ', $key)),
                'collected' => round($collected, 2),
                'cashed_out' => round($paid, 2),
                'pending_out' => round($pending, 2),
                'gap' => round($collected - $paid - $pending, 2),
            ];
        }

        usort($rows, fn ($a, $b) => abs($b['gap']) <=> abs($a['gap']));

        return response()->json(['data' => $rows]);
    }

    /**
     * List COD cashouts with filters.
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'status' => 'nullable|in:pending,completed,cancelled',
            'vendor_name' => 'nullable|string|max:255',
            'staff_id' => 'nullable|uuid',
            'payment_method' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = CodCashout::where('company_id', $companyId)
            ->with(['createdByUser', 'staff:id,name'])
            // Asked for by the COD Cashout page. Left out elsewhere: a
            // connector's list of a hundred is long enough already.
            ->when($request->boolean('with_invoices'), fn ($q) => $q->with(['dmsInvoices', 'holds']));

        if (! empty($validated['start_date'])) {
            $query->whereDateFrom('date', $validated['start_date']);
        }

        if (! empty($validated['end_date'])) {
            $query->whereDateUpTo('date', $validated['end_date']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['vendor_name'])) {
            $query->where('vendor_name', 'like', "%{$validated['vendor_name']}%");
        }

        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (! empty($validated['payment_method'])) {
            $query->where('payment_method', $validated['payment_method']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $cashouts = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json($cashouts);
    }

    /**
     * Create a new COD cashout entry.
     */
    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'vendor_name' => 'required|string|max:255',
            'staff_id' => ['nullable', 'uuid', Rule::exists('staff', 'id')->where('company_id', $companyId)],
            'date' => 'required|date_format:Y-m-d',
            'collection_amount' => 'required|numeric|min:0',
            'cashout_amount' => 'required|numeric|min:0',
            'commission' => 'nullable|numeric|min:0',
            'total_cod_payment' => 'nullable|numeric|min:0',
            'inside_valley_charges' => 'nullable|numeric|min:0',
            'outside_valley_charges' => 'nullable|numeric|min:0',
            'banking_charges' => 'nullable|numeric|min:0',
            'cancellation_charges' => 'nullable|numeric|min:0',
            'additional_charges' => 'nullable|numeric|min:0',
            'additional_charges_label' => 'nullable|string|max:255',
            'extra_charges' => 'nullable|array|max:20',
            'extra_charges.*.label' => 'required|string|max:100',
            'extra_charges.*.amount' => 'required|numeric|min:0.01',
            'payment_method' => 'nullable|string|max:100',
            'payment_lines' => 'nullable|array|min:1',
            'payment_lines.*.payment_method' => 'required_with:payment_lines|string|max:100',
            'payment_lines.*.amount' => 'required_with:payment_lines|numeric|min:0.01',
            'reference_no' => 'required|string|max:100',
            'description' => 'nullable|string|max:1000',
            'status' => 'sometimes|in:pending,completed,cancelled',
            'attachment_url' => 'nullable|url',
        ]);

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;
        $validated['status'] = $validated['status'] ?? 'pending';
        $this->itemiseExtraCharges($validated);
        $this->refuseSecondCashout($companyId, $validated['reference_no']);
        $this->refuseWithoutInvoice($companyId, $validated['reference_no']);

        // Normalise the payout allocation (single method vs. split across
        // methods) and block the entry when a chosen method lacks balance.
        $this->applyPaymentAllocation($validated, $companyId, checkBalance: true);

        $codCashout = DB::transaction(function () use ($validated, $request) {
            $cashout = CodCashout::create($validated);
            // Emit the matching "Delivery charges" income Transaction so the
            // service-charge revenue shows up on P&L and on the per-method
            // income list. The Transaction is marked source='cod_cashout'
            // so PaymentBalanceService can exclude it from the channel
            // balance — that bucket math already retains charges as the
            // gap between cod_collection inflow and cashout_amount outflow,
            // so counting income on top would double-count.
            $this->syncIncomeTransaction($cashout, $request->user()->id);

            return $cashout;
        });

        $codCashout->load(['createdByUser', 'staff:id,name']);

        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_COD_CASHOUT, 'COD cashout created', [
            'Vendor' => $codCashout->vendor_name,
            'Cashout amount' => number_format((float) $codCashout->cashout_amount, 2),
            'Commission' => number_format((float) ($codCashout->commission ?? 0), 2),
            'Date' => $codCashout->date,
            'Payment method' => $codCashout->payment_method,
            'Created by' => $request->user()->name ?? $request->user()->email,
        ]);

        return response()->json($codCashout, 201);
    }

    /**
     * Get a specific COD cashout entry.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $codCashout = CodCashout::where('company_id', $companyId)
            ->with(['createdByUser', 'staff:id,name'])
            ->findOrFail($id);

        return response()->json($codCashout);
    }

    /**
     * Update a COD cashout entry.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $codCashout = CodCashout::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'vendor_name' => 'sometimes|required|string|max:255',
            'staff_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('staff', 'id')->where('company_id', $companyId)],
            'date' => 'sometimes|required|date_format:Y-m-d',
            'collection_amount' => 'sometimes|required|numeric|min:0',
            'cashout_amount' => 'sometimes|required|numeric|min:0',
            'commission' => 'sometimes|nullable|numeric|min:0',
            'total_cod_payment' => 'sometimes|nullable|numeric|min:0',
            'inside_valley_charges' => 'sometimes|nullable|numeric|min:0',
            'outside_valley_charges' => 'sometimes|nullable|numeric|min:0',
            'banking_charges' => 'sometimes|nullable|numeric|min:0',
            'cancellation_charges' => 'sometimes|nullable|numeric|min:0',
            'additional_charges' => 'sometimes|nullable|numeric|min:0',
            'additional_charges_label' => 'sometimes|nullable|string|max:255',
            'extra_charges' => 'sometimes|nullable|array|max:20',
            'extra_charges.*.label' => 'required|string|max:100',
            'extra_charges.*.amount' => 'required|numeric|min:0.01',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'payment_lines' => 'sometimes|nullable|array|min:1',
            'payment_lines.*.payment_method' => 'required_with:payment_lines|string|max:100',
            'payment_lines.*.amount' => 'required_with:payment_lines|numeric|min:0.01',
            'reference_no' => 'sometimes|required|string|max:100',
            'description' => 'sometimes|nullable|string|max:1000',
            'status' => 'sometimes|required|in:pending,completed,cancelled',
            'attachment_url' => 'sometimes|nullable|url',
        ]);

        $this->itemiseExtraCharges($validated);
        if (isset($validated['reference_no']) && $validated['reference_no'] !== $codCashout->reference_no) {
            $this->refuseSecondCashout($companyId, $validated['reference_no'], $codCashout->id);
            $this->refuseWithoutInvoice($companyId, $validated['reference_no']);
        }

        // Re-normalise the allocation when the payout or its split changes.
        // Match the historical update() behaviour of not re-checking balance.
        if (array_key_exists('payment_lines', $validated) || array_key_exists('payment_method', $validated)) {
            // Fall back to the stored net when the payout isn't being changed.
            $validated['cashout_amount'] = $validated['cashout_amount'] ?? (float) $codCashout->cashout_amount;
            $this->applyPaymentAllocation($validated, $companyId, checkBalance: false);
        }

        DB::transaction(function () use ($codCashout, $validated, $request) {
            $codCashout->update($validated);
            // Keep the linked "Delivery charges" income Transaction in sync
            // when amounts, payment_method, vendor name, or date change.
            $this->syncIncomeTransaction($codCashout->fresh(), $request->user()->id);
        });
        $codCashout->load(['createdByUser', 'staff:id,name']);

        return response()->json($codCashout);
    }

    public function approve(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }
        $entry = CodCashout::where('company_id', $companyId)->findOrFail($id);
        // One filled in from a DMS invoice has no payment method until the
        // person paying chooses it. Approved like that, the money would leave
        // no account and its charges would never reach the books.
        if (blank($entry->payment_method)) {
            return response()->json(['message' => 'Choose how it was paid first: open Edit and pick the payment method.'], 422);
        }
        $entry->updateQuietly([
            'status' => 'completed',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $entry->writeEntryLog('approved');
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_COD_CASHOUT, 'COD cashout approved', [
            'Vendor' => $entry->vendor_name,
            'Cashout amount' => number_format((float) $entry->cashout_amount, 2),
            'Approved by' => $request->user()->name ?? $request->user()->email,
        ], '#22c55e');
        // Flush the approval to the marketing site immediately rather than
        // waiting for the scheduled marketing:sync-cod-cashouts run. Reuses the
        // same service: best-effort, a silent no-op until MARKETING_SYNC_URL is
        // set, and never throws into the approve response.
        app(MarketingCodSync::class)->run();

        return response()->json($entry->fresh());
    }

    public function reject(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can reject entries'], 403);
        }
        $entry = CodCashout::where('company_id', $companyId)->findOrFail($id);
        $entry->updateQuietly(['status' => 'cancelled']);
        $entry->writeEntryLog('rejected', [], $request->input('reason'));
        VendorHolds::drop($entry);
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_COD_CASHOUT, 'COD cashout rejected', [
            'Vendor' => $entry->vendor_name,
            'Cashout amount' => number_format((float) $entry->cashout_amount, 2),
            'Rejected by' => $request->user()->name ?? $request->user()->email,
        ], '#ef4444');

        return response()->json($entry->fresh());
    }

    /**
     * Delete a COD cashout entry.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $codCashout = CodCashout::where('company_id', $companyId)
            ->findOrFail($id);

        $reason = $request->input('reason');

        DB::transaction(function () use ($codCashout, $companyId, $reason) {
            // Cascade-delete the sibling income transaction this cashout
            // created (the service-charges row in P&L). Without this the
            // income stays on the books even though its source is gone.
            // Reason propagates so the audit log shows why both rows were
            // removed in the same admin action.
            $linked = Transaction::where('company_id', $companyId)
                ->where('source', 'cod_cashout')
                ->where('source_id', $codCashout->id)
                ->get();
            foreach ($linked as $txn) {
                $txn->deletionReason = $reason;
                $txn->delete();
            }

            $codCashout->deletionReason = $reason;
            $codCashout->delete();
        });

        return response()->json(['message' => 'COD cashout entry deleted successfully']);
    }

    /**
     * Extra charges sent one by one become the total and label everything else
     * reads. A caller that only knows the total drops the list, so the two
     * never disagree.
     */
    private function itemiseExtraCharges(array &$validated): void
    {
        if (array_key_exists('extra_charges', $validated)) {
            $validated = array_merge($validated, CashoutsFromInvoices::extras($validated['extra_charges']));
        } elseif (array_key_exists('additional_charges', $validated)) {
            $validated['extra_charges'] = null;
        }
    }

    /** One DMS invoice, one cashout: only while cashouts are filled from invoices. */
    private function refuseSecondCashout(string $companyId, string $reference, ?string $except = null): void
    {
        if (! CashoutInvoiceSetting::isOn($companyId)) {
            return;
        }
        $billed = DmsInvoice::where('company_id', $companyId)->whereIn('number', InvoiceNumbers::in($reference))
            ->whereNotNull('vendor_bill_id')->with('bill')->first();
        if ($billed) {
            abort(response()->json([
                'message' => "Invoice {$billed->number} is on delivery bill {$billed->bill?->bill_no}. Cancel that bill first, or take it off this vendor's cashout.",
            ], 422));
        }
        $first = InvoiceNumbers::paidBy($companyId, InvoiceNumbers::in($reference), $except);
        if ($first) {
            abort(response()->json([
                'message' => "Invoice {$first->reference_no} already has a cashout for {$first->vendor_name}, {$first->invoice_no}. Open that one instead.",
            ], 422));
        }
    }

    /**
     * While cashouts come from the DMS, one is only for an invoice the DMS has
     * made. Cashouts already here are asked only when their reference changes.
     */
    private function refuseWithoutInvoice(string $companyId, string $reference): void
    {
        if (! InvoiceLookup::required($companyId)) {
            return;
        }
        $no = fn (string $message, int $status = 422) => abort(response()->json(['message' => $message], $status));

        $numbers = InvoiceNumbers::in($reference);
        if ($numbers === []) {
            $no('A cashout needs its DMS invoice. Put the invoice number as its reference, like 27758, or 27757/27758 for two.');
        }
        try {
            $missing = array_diff($numbers, array_map('strval', array_keys(app(InvoiceLookup::class)->find($companyId, $numbers))));
        } catch (\Throwable $e) {
            report($e);
            $no('The DMS did not answer, so the invoice could not be checked. Try again in a minute.', 502);
        }
        if ($missing !== []) {
            $no('The DMS has no invoice '.implode(' or ', $missing).'. Generate it there first, then add the cashout.');
        }
    }

    /**
     * Normalise the payout allocation on $validated in place.
     *
     * When `payment_lines` holds two or more {payment_method, amount} entries,
     * they must add up to `cashout_amount`; the row is then tagged
     * payment_method='mixed' and (when $checkBalance) each method is verified
     * to have enough available balance. A single line collapses back to a
     * plain single-method payout; no lines leaves the existing behaviour.
     */
    private function applyPaymentAllocation(array &$validated, string $companyId, bool $checkBalance): void
    {
        $cashout = round((float) ($validated['cashout_amount'] ?? 0), 2);
        $lines = $validated['payment_lines'] ?? null;

        $norm = [];
        if (is_array($lines)) {
            foreach ($lines as $l) {
                $method = trim((string) ($l['payment_method'] ?? ''));
                $amount = round((float) ($l['amount'] ?? 0), 2);
                if ($method === '' || $amount <= 0) {
                    continue;
                }
                $norm[] = ['payment_method' => $method, 'amount' => $amount];
            }
        }

        // Zero or one usable line → single-method payout; don't tag 'mixed'.
        if (count($norm) <= 1) {
            if (count($norm) === 1) {
                $validated['payment_method'] = $norm[0]['payment_method'];
            }
            $validated['payment_lines'] = null;
            if ($checkBalance && ! empty($validated['payment_method'])) {
                app(PaymentBalanceService::class)->assertSufficient(
                    $companyId,
                    $validated['payment_method'],
                    $cashout,
                );
            }

            return;
        }

        $sum = round(array_sum(array_column($norm, 'amount')), 2);
        if (abs($sum - $cashout) > 0.01) {
            abort(response()->json([
                'message' => 'Payment method amounts ('.number_format($sum, 2)
                    .') must add up to the net cashout ('.number_format($cashout, 2).').',
            ], 422));
        }

        // Aggregate duplicate methods before the per-method sufficiency check.
        $byMethod = [];
        foreach ($norm as $l) {
            $byMethod[$l['payment_method']] = ($byMethod[$l['payment_method']] ?? 0) + $l['amount'];
        }

        if ($checkBalance) {
            $svc = app(PaymentBalanceService::class);
            foreach ($byMethod as $method => $amount) {
                $svc->assertSufficient($companyId, $method, round($amount, 2));
            }
        }

        $validated['payment_lines'] = $norm;
        $validated['payment_method'] = 'mixed';
    }

    /**
     * The method a split cashout's income/charges should be attributed to on
     * P&L — the largest line. Single-method rows use their own method.
     */
    private function primaryMethod(CodCashout $cashout): ?string
    {
        $lines = is_array($cashout->payment_lines) ? $cashout->payment_lines : [];
        if (! empty($lines)) {
            usort($lines, fn ($a, $b) => (float) ($b['amount'] ?? 0) <=> (float) ($a['amount'] ?? 0));

            return ((string) ($lines[0]['payment_method'] ?? '')) ?: null;
        }

        return $cashout->payment_method ?: null;
    }

    /**
     * Create-or-update the income Transaction that mirrors a cashout's
     * total service charges. Tagged source='cod_cashout' / source_id so
     * PaymentBalanceService can exclude it from the channel balance (the
     * balance already retains the charges as the cod_collection minus
     * cashout_amount difference) and the destroy() handler can cascade.
     *
     * Skips emission when:
     *   - cashout has no payment_method (we can't attribute it),
     *   - charges total to zero (nothing to book).
     */
    private function syncIncomeTransaction(CodCashout $cashout, ?string $userId): void
    {
        $charges = (float) ($cashout->commission ?? 0)
            + (float) ($cashout->inside_valley_charges ?? 0)
            + (float) ($cashout->outside_valley_charges ?? 0)
            + (float) ($cashout->banking_charges ?? 0)
            + (float) ($cashout->cancellation_charges ?? 0)
            + (float) ($cashout->additional_charges ?? 0);

        $existing = Transaction::where('company_id', $cashout->company_id)
            ->where('source', 'cod_cashout')
            ->where('source_id', $cashout->id)
            ->first();

        // No payment method or no charges → nothing to book. If a stale
        // income row exists from a previous save, drop it so we don't
        // leave a zero-amount or mis-attributed transaction behind.
        $attributionMethod = $this->primaryMethod($cashout);
        if (empty($attributionMethod) || $charges <= 0.0001) {
            if ($existing) {
                $existing->delete();
            }

            return;
        }

        $categoryId = Category::deliveryCharges($cashout->company_id)->id;
        $particulars = 'COD service charges — '.($cashout->vendor_name ?: 'vendor');
        $payload = [
            'type' => 'income',
            'amount' => round($charges, 2),
            'date' => $cashout->date,
            'payment_method' => $attributionMethod,
            'category_id' => $categoryId,
            'particulars' => $particulars,
            'status' => 'approved',
        ];

        if ($existing) {
            $existing->update($payload);

            return;
        }

        Transaction::create($payload + [
            'company_id' => $cashout->company_id,
            'source' => 'cod_cashout',
            'source_id' => $cashout->id,
            'created_by_id' => $userId,
        ]);
    }
}
