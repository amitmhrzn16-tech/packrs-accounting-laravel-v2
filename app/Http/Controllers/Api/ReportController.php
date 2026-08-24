<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CreditorEntry;
use App\Models\LiabilityEntry;
use App\Models\SalaryPayment;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Profit & Loss report.
     *
     * Income  = regular income transactions + COD charges earned
     *           (commission + inside_valley + outside_valley + banking + cancellation)
     *           — excludes COD additional_charges.
     * Expense = regular expense transactions.
     * Deductions = advance payments + salary payments (net).
     * P&L     = Income - Expense - Advances - Salary.
     *
     * Optional `period` param (daily|weekly|monthly) returns a grouped time-series.
     */
    /**
     * What is owed, in both directions, as of now.
     *
     * Beside the profit, never inside it. Neither figure is a profit or a loss:
     * a receivable is revenue somebody has already recognised and not yet been
     * paid for, and a loan's principal is not an expense — only its interest
     * is. Folding either into the bottom line would misstate it, and by the
     * principal a loan is usually the largest number in the system.
     *
     * They belong on the page because "we made 29,105 this period" and "we owe
     * 400,000" are read together or not at all — the profit alone has talked
     * businesses into spending money they did not have.
     *
     * Deliberately not date-filtered: an outstanding balance is a position at a
     * moment, not a total over a period, and trimming it to the report's dates
     * would show a debt shrinking every time somebody narrowed the range.
     *
     * @return array<string, mixed>
     */
    private function outstandingPosition(string $companyId): array
    {
        $creditors = CreditorEntry::where('company_id', $companyId)
            ->where('status', 'outstanding')
            ->get();

        $payables = LiabilityEntry::where('company_id', $companyId)
            ->where('status', 'outstanding')
            ->get();

        return [
            'receivable' => [
                'entries' => $creditors->count(),
                // Charges due less any COD still held for them — the model's own
                // netting, because a gross figure overstates what will arrive.
                'amount' => round((float) $creditors->sum(fn ($c) => $c->totalToCollect()), 2),
            ],
            'payable' => [
                'entries' => $payables->count(),
                'amount' => round(
                    (float) $payables->sum(fn ($l) => (float) $l->amount - (float) $l->paid_amount),
                    2,
                ),
            ],
        ];
    }

    public function profitLoss(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'period' => 'nullable|in:daily,weekly,monthly',
        ]);

        $start = $validated['start_date'];
        $end = $validated['end_date'];
        $period = $validated['period'] ?? null;

        // Exclude income rows that were auto-created by COD cashout
        // settlement (`source = 'cod_cashout'`) — those represent the
        // service-charges revenue and are already counted on the
        // dedicated `income.cod_charges` line below. Without this
        // exclusion every COD charge gets summed twice (once as a
        // transaction, once as a COD charge), making "Income from
        // transactions" and "Income from COD charges" identical for
        // companies whose only income source is COD cashout.
        $incomeTxn = (float) Transaction::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->where('type', 'income')
            ->where(function ($q) {
                $q->where('source', '!=', 'cod_cashout')->orWhereNull('source');
            })
            ->sum('amount');

        $expenseTxn = (float) Transaction::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->where('type', 'expense')
            ->sum('amount');

        $codRow = CodCashout::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->whereNotIn('status', ['cancelled'])
            ->selectRaw('
                COALESCE(SUM(commission), 0) as commission,
                COALESCE(SUM(inside_valley_charges), 0) as inside_valley,
                COALESCE(SUM(outside_valley_charges), 0) as outside_valley,
                COALESCE(SUM(banking_charges), 0) as banking,
                COALESCE(SUM(cancellation_charges), 0) as cancellation,
                COALESCE(SUM(additional_charges), 0) as additional
            ')
            ->first();

        $codCharges = [
            'commission' => (float) $codRow->commission,
            'inside_valley_charges' => (float) $codRow->inside_valley,
            'outside_valley_charges' => (float) $codRow->outside_valley,
            'banking_charges' => (float) $codRow->banking,
            'cancellation_charges' => (float) $codRow->cancellation,
            'additional_charges' => (float) $codRow->additional,
        ];
        $codChargesTotal = array_sum($codCharges);
        // Kept on the response for back-compat with frontends that still
        // read this field. Always 0 now — `additional_charges` is included
        // in the breakdown above.
        $codAdditional = 0.0;

        $advances = (float) AdvancePayment::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->whereNotIn('status', ['cancelled'])
            ->sum('amount');

        $salaries = (float) SalaryPayment::where('company_id', $companyId)
            ->where('month', '>=', substr($start, 0, 7))
            ->where('month', '<=', substr($end, 0, 7))
            ->where('status', 'paid')
            ->sum('net_amount');

        // ─── WHOSE CHARGES ARE THESE? ───────────────────────────────────────
        // Commission and the delivery charges are the courier's revenue, so on
        // a courier's P&L they belong in income. On a vendor's they are the
        // opposite: money the courier kept out of the vendor's own collection —
        // a cost of getting goods to the customer, not something they earned.
        //
        // Counting them as the vendor's income overstated their profit by twice
        // the fee: once by adding what they paid to what they made, and again
        // because the same charges now post as an expense transaction when a
        // cashout is mirrored. A vendor's P&L is their income and expense
        // entries, and nothing else.
        // `buysFromVendors()`, not `isVendorPortal()`: the portal link is one way
        // to know a company is a shop, but it can be absent — a shop set up by
        // hand, or one whose vendor row has not been linked yet — and until it
        // exists the report called that shop a courier and handed it the
        // courier's fees as revenue. Its own profile says what it is regardless.
        $isVendor = Company::find($companyId)?->buysFromVendors() ?? false;
        $codChargesInIncome = $isVendor ? 0.0 : $codChargesTotal;

        $totalIncome = $incomeTxn + $codChargesInIncome;
        $totalExpense = $expenseTxn;
        $netProfit = $totalIncome - $totalExpense - $advances - $salaries;

        $response = [
            'period' => ['start' => $start, 'end' => $end],
            'income' => [
                'transactions' => $incomeTxn,
                'cod_charges' => $codChargesInIncome,
                'cod_charges_breakdown' => $isVendor ? [] : $codCharges,
                'total' => $totalIncome,
            ],
            // Says plainly why a vendor's report has no COD charge line, rather
            // than leaving a zero somebody has to interpret.
            'perspective' => $isVendor ? 'vendor' : 'courier',
            'position' => $this->outstandingPosition($companyId),
            'expense' => [
                'transactions' => $expenseTxn,
                'total' => $totalExpense,
            ],
            'deductions' => [
                'advances' => $advances,
                'salaries' => $salaries,
                'total' => $advances + $salaries,
            ],
            'cod_additional_charges_excluded' => $codAdditional,
            'net_profit' => $netProfit,
        ];

        if ($period) {
            $response['series'] = $this->buildSeries($companyId, $start, $end, $period);
        }

        return response()->json($response);
    }

    private function buildSeries(string $companyId, string $start, string $end, string $period): array
    {
        // Three dialects, not two. `DATE_FORMAT` was the fallback for anything
        // that wasn't Postgres, so on sqlite — what the tests run on — asking
        // for a chart threw, and no test could cover this method at all.
        $driver = DB::connection()->getDriverName();
        $dateExpr = match ($driver) {
            'pgsql' => match ($period) {
                'daily' => "to_char(date, 'YYYY-MM-DD')",
                'weekly' => "to_char(date_trunc('week', date), 'YYYY-MM-DD')",
                'monthly' => "to_char(date, 'YYYY-MM')",
            },
            'sqlite' => match ($period) {
                'daily' => "strftime('%Y-%m-%d', date)",
                // Monday-based, to match WEEKDAY() and date_trunc('week').
                'weekly' => "date(date, '-' || ((strftime('%w', date) + 6) % 7) || ' days')",
                'monthly' => "strftime('%Y-%m', date)",
            },
            default => match ($period) {
                'daily' => "DATE_FORMAT(date, '%Y-%m-%d')",
                'weekly' => "DATE_FORMAT(DATE_SUB(date, INTERVAL WEEKDAY(date) DAY), '%Y-%m-%d')",
                'monthly' => "DATE_FORMAT(date, '%Y-%m')",
            },
        };

        // Same dedup as profitLoss(): exclude cod_cashout-sourced income
        // rows from the transaction series; they're already represented
        // by the COD bars below.
        $txnRows = Transaction::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->where(function ($q) {
                $q->where('type', '!=', 'income')
                    ->orWhere(function ($q2) {
                        $q2->where('source', '!=', 'cod_cashout')->orWhereNull('source');
                    });
            })
            ->selectRaw("$dateExpr as bucket, type, SUM(amount) as total")
            ->groupBy('bucket', 'type')
            ->orderBy('bucket')
            ->get();

        // Same rule as the summary: on a vendor's books these charges are a cost
        // they paid, not income they earned, so the series must not carry them
        // either — otherwise the chart contradicts the totals above it.
        $codRows = Company::find($companyId)?->buysFromVendors()
            ? collect()
            : CodCashout::where('company_id', $companyId)
                ->whereBetween('date', [$start, $end])
                ->whereNotIn('status', ['cancelled'])
                ->selectRaw("$dateExpr as bucket,
                COALESCE(SUM(commission), 0) + COALESCE(SUM(inside_valley_charges), 0) +
                COALESCE(SUM(outside_valley_charges), 0) + COALESCE(SUM(banking_charges), 0) +
                COALESCE(SUM(cancellation_charges), 0) + COALESCE(SUM(additional_charges), 0)
                as cod_income")
                ->groupBy('bucket')
                ->orderBy('bucket')
                ->get();

        $advanceRows = AdvancePayment::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->whereNotIn('status', ['cancelled'])
            ->selectRaw("$dateExpr as bucket, SUM(amount) as total")
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get();

        $buckets = [];
        foreach ($txnRows as $r) {
            $buckets[$r->bucket] ??= ['bucket' => $r->bucket, 'income' => 0, 'cod_income' => 0, 'expense' => 0, 'advances' => 0, 'net' => 0];
            if ($r->type === 'income') {
                $buckets[$r->bucket]['income'] = (float) $r->total;
            }
            if ($r->type === 'expense') {
                $buckets[$r->bucket]['expense'] = (float) $r->total;
            }
        }
        foreach ($codRows as $r) {
            $buckets[$r->bucket] ??= ['bucket' => $r->bucket, 'income' => 0, 'cod_income' => 0, 'expense' => 0, 'advances' => 0, 'net' => 0];
            $buckets[$r->bucket]['cod_income'] = (float) $r->cod_income;
        }
        foreach ($advanceRows as $r) {
            $buckets[$r->bucket] ??= ['bucket' => $r->bucket, 'income' => 0, 'cod_income' => 0, 'expense' => 0, 'advances' => 0, 'net' => 0];
            $buckets[$r->bucket]['advances'] = (float) $r->total;
        }
        foreach ($buckets as &$b) {
            $b['net'] = $b['income'] + $b['cod_income'] - $b['expense'] - $b['advances'];
        }

        ksort($buckets);

        return array_values($buckets);
    }

    /**
     * Generate comprehensive financial report with breakdowns.
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
        ]);

        $startDate = $validated['start_date'];
        $endDate = $validated['end_date'];

        $company = Company::findOrFail($companyId);

        // Base query — fully qualify columns so adding joins downstream
        // (category_breakdown) doesn't produce ambiguous column errors.
        $query = Transaction::where('transactions.company_id', $companyId)
            ->whereBetween('transactions.date', [$startDate, $endDate]);

        // Total income and expense
        $totalIncome = (clone $query)->where('type', 'income')->sum('amount');
        $totalExpense = (clone $query)->where('type', 'expense')->sum('amount');
        $netTotal = $totalIncome - $totalExpense;

        // Monthly breakdown (portable across MySQL/PostgreSQL).
        $driver = DB::connection()->getDriverName();
        $monthExpr = $driver === 'pgsql'
            ? "to_char(date, 'YYYY-MM')"
            : "DATE_FORMAT(date, '%Y-%m')";

        $monthlyBreakdown = (clone $query)
            ->selectRaw("$monthExpr as month, type, SUM(amount) as total")
            ->groupBy('month', 'type')
            ->orderBy('month')
            ->get()
            ->groupBy('month')
            ->map(function ($items) {
                return [
                    'month' => $items[0]->month,
                    'income' => $items->where('type', 'income')->sum('total'),
                    'expense' => $items->where('type', 'expense')->sum('total'),
                ];
            });

        // Category breakdown
        $categoryBreakdown = (clone $query)
            ->selectRaw('transactions.category_id, categories.name, transactions.type as txn_type, SUM(transactions.amount) as total')
            ->join('categories', 'transactions.category_id', '=', 'categories.id')
            ->groupBy('transactions.category_id', 'categories.name', 'transactions.type')
            ->orderByDesc('total')
            ->get()
            ->groupBy('category_id')
            ->map(function ($items) {
                return [
                    'category_id' => $items[0]->category_id,
                    'category_name' => $items[0]->name,
                    'income' => $items->where('txn_type', 'income')->sum('total'),
                    'expense' => $items->where('txn_type', 'expense')->sum('total'),
                ];
            });

        // Payment method breakdown
        $paymentMethodBreakdown = (clone $query)
            ->selectRaw('payment_method, type, SUM(amount) as total')
            ->whereNotNull('payment_method')
            ->groupBy('payment_method', 'type')
            ->orderByDesc('total')
            ->get()
            ->groupBy('payment_method')
            ->map(function ($items) {
                return [
                    'payment_method' => $items[0]->payment_method,
                    'income' => $items->where('type', 'income')->sum('total'),
                    'expense' => $items->where('type', 'expense')->sum('total'),
                ];
            });

        // Transaction count
        $transactionCount = (clone $query)->count();

        return response()->json([
            'company_id' => $companyId,
            'company_name' => $company->name,
            'date_range' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'total_income' => (float) $totalIncome,
                'total_expense' => (float) $totalExpense,
                'net_total' => (float) $netTotal,
                'transaction_count' => $transactionCount,
            ],
            'monthly_breakdown' => $monthlyBreakdown->values(),
            'category_breakdown' => $categoryBreakdown->values(),
            'payment_method_breakdown' => $paymentMethodBreakdown->values(),
        ]);
    }
}
