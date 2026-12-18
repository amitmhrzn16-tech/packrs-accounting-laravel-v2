<?php

namespace App\Services\Accounting;

use App\Models\AdvancePayment;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\SalaryPayment;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * The Profit & Loss page's figures, and what each one is waiting on.
 *
 * ─── TWO PLACES INCOME LIVES ────────────────────────────────────────────────
 * The Profit & Loss page does not read the journal. It reads the company's own
 * records directly:
 *
 *   income  = income transactions (not the ones a COD cashout wrote)
 *           + the service charges on every COD cashout that is not cancelled
 *   expense = expense transactions
 *   then advances and paid salaries come off
 *
 * The journal only learns about those records when the nightly
 * `accounting:backfill` run converts them. So the journal's income statement
 * and this page agree only up to the last night that run succeeded; after that
 * the journal reads nothing and this page still reads everything. Both are
 * true, and somebody asking "what did we earn" needs to see both side by side
 * with the reason they differ, rather than one of them reading zero.
 *
 * ─── WHY COD CASHOUTS ARE COUNTED HERE AND NOT THEIR INCOME ROWS ────────────
 * Saving a cashout writes an income transaction for its service charges
 * (`source = cod_cashout`, status approved, category "Delivery charges"). The
 * page counts the charges from the cashout itself instead, and leaves that row
 * out, so a charge is never counted twice. A cashout drafted by the DMS sync
 * has no payment method yet, so it has no income row at all until somebody
 * fills it in — its charges are still on the page, read from the cashout.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `summary()` is what ReportController::profitLoss answers with, moved here so
 * the Claude connector reports the same number the page shows rather than a
 * second copy of the arithmetic. `byStatus()` is the same money cut by its
 * approval status, which the page does not show.
 */
class ProfitLossReport
{
    /** The six charge columns on a cashout, all of them the courier's income. */
    public const CHARGE_FIELDS = [
        'commission',
        'inside_valley_charges',
        'outside_valley_charges',
        'banking_charges',
        'cancellation_charges',
        'additional_charges',
    ];

    /**
     * Exactly the figures the Profit & Loss page shows.
     *
     * Dates are compared as the page compares them (`whereBetween` on the
     * date strings), so this and the page cannot disagree about a boundary.
     *
     * @return array{income: array, perspective: string, expense: array, deductions: array, cod_additional_charges_excluded: float, net_profit: float}
     */
    public function summary(string $companyId, string $start, string $end): array
    {
        // Income rows written by a COD cashout are left out: their charges are
        // counted from the cashout itself on the cod_charges line.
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

        // On a courier's P&L the commission and delivery charges are revenue.
        // On a vendor shop's they are what the courier kept out of its
        // collection — a cost, already posted as an expense when the cashout
        // is mirrored — so they are not its income. See ReportController.
        $isVendor = Company::find($companyId)?->buysFromVendors() ?? false;
        $codChargesInIncome = $isVendor ? 0.0 : $codChargesTotal;

        $totalIncome = $incomeTxn + $codChargesInIncome;
        $totalExpense = $expenseTxn;
        $netProfit = $totalIncome - $totalExpense - $advances - $salaries;

        return [
            'income' => [
                'transactions' => $incomeTxn,
                'cod_charges' => $codChargesInIncome,
                'cod_charges_breakdown' => $isVendor ? [] : $codCharges,
                'total' => $totalIncome,
            ],
            'perspective' => $isVendor ? 'vendor' : 'courier',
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
    }

    /**
     * The same money as `summary()`, cut by where it stands.
     *
     * Status names are the app's own, unchanged: a transaction is
     * pending / approved / rejected, a COD cashout is pending / completed /
     * cancelled. Nothing is relabelled, because "approved" here and on the
     * Transactions page have to mean the same thing.
     *
     * @return array<string, mixed>
     */
    public function byStatus(string $companyId, string $start, string $end): array
    {
        $isVendor = Company::find($companyId)?->buysFromVendors() ?? false;

        $txn = fn (string $type) => Transaction::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->where('type', $type);

        $grouped = fn ($query, string $by) => $query
            ->selectRaw("{$by} as k, COUNT(*) as n, COALESCE(SUM(amount), 0) as total")
            ->groupBy($by)
            ->get()
            ->mapWithKeys(fn ($r) => [(string) ($r->k ?? 'none') => [
                'count' => (int) $r->n,
                'amount' => round((float) $r->total, 2),
            ]])
            ->all();

        $notFromCashout = fn ($q) => $q->where(function ($q) {
            $q->where('source', '!=', 'cod_cashout')->orWhereNull('source');
        });

        $income = $notFromCashout($txn('income'));

        // The cashouts, by their own status, with every charge column.
        $chargeSum = implode(' + ', array_map(fn ($f) => "COALESCE({$f}, 0)", self::CHARGE_FIELDS));
        $cashouts = CodCashout::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->selectRaw(
                'status, COUNT(*) as n, COALESCE(SUM(collection_amount), 0) as collected, '
                .'COALESCE(SUM(total_cod_payment), 0) as total_cod_payment, '
                .implode(', ', array_map(fn ($f) => "COALESCE(SUM({$f}), 0) as {$f}", self::CHARGE_FIELDS))
                .", COALESCE(SUM({$chargeSum}), 0) as charges"
            )
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn ($r) => [(string) $r->status => [
                'count' => (int) $r->n,
                'collection_amount' => round((float) $r->collected, 2),
                'total_cod_payment' => round((float) $r->total_cod_payment, 2),
                'charges' => round((float) $r->charges, 2),
                'charges_breakdown' => collect(self::CHARGE_FIELDS)
                    ->mapWithKeys(fn ($f) => [$f => round((float) $r->{$f}, 2)])
                    ->all(),
            ]])
            ->all();

        // How many live cashouts have the income row saving one writes, and
        // how much charge sits on the ones that do not have it yet (the DMS
        // drafts, until somebody fills in a payment method). Asked of the
        // database rather than by loading ids: a year of cashouts is
        // thousands of rows, more than a bound IN list should carry.
        $live = fn () => CodCashout::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->whereNotIn('status', ['cancelled']);

        $withoutRow = $live()->whereNotExists(fn ($q) => $q
            ->select(DB::raw(1))
            ->from('transactions')
            ->whereColumn('transactions.source_id', 'cod_cashouts.id')
            ->where('transactions.source', 'cod_cashout')
            ->where('transactions.type', 'income'));

        $withoutRowCount = (clone $withoutRow)->count();
        $withoutRowCharges = (float) $withoutRow->selectRaw("COALESCE(SUM({$chargeSum}), 0) as charges")
            ->value('charges');

        $serviceChargeRows = $txn('income')->where('source', 'cod_cashout');

        $codIncome = [
            'pending' => round((float) ($cashouts['pending']['charges'] ?? 0), 2),
            'completed' => round((float) ($cashouts['completed']['charges'] ?? 0), 2),
        ];

        $incomeByStatus = $grouped(clone $income, 'status');
        $expenseByStatus = $grouped($txn('expense'), 'status');

        return [
            'statuses' => [
                'transactions' => ['pending', 'approved', 'rejected'],
                'cod_cashouts' => ['pending', 'completed', 'cancelled'],
            ],
            'income_transactions' => [
                'by_status' => $incomeByStatus,
                'by_source' => $grouped(clone $income, 'source'),
            ],
            'cod_cashouts' => [
                'by_status' => $cashouts,
                'service_charge_income_rows' => [
                    'by_status' => $grouped(clone $serviceChargeRows, 'status'),
                    'live_cashouts' => $live()->count(),
                    'live_cashouts_without_income_row' => $withoutRowCount,
                    'charges_on_cashouts_without_income_row' => round($withoutRowCharges, 2),
                ],
            ],
            'expense_transactions' => [
                'by_status' => $expenseByStatus,
                'by_source' => $grouped($txn('expense'), 'source'),
            ],
            // The courier's income that has been signed off: approved income
            // transactions, plus the charges on cashouts that are completed.
            // Not the page's total — that counts pending and rejected rows too.
            'approved_only' => [
                'income_transactions' => (float) ($incomeByStatus['approved']['amount'] ?? 0),
                'cod_charges_completed' => $isVendor ? 0.0 : $codIncome['completed'],
                'income_total' => round(
                    (float) ($incomeByStatus['approved']['amount'] ?? 0)
                        + ($isVendor ? 0.0 : $codIncome['completed']),
                    2,
                ),
                'expense_transactions' => (float) ($expenseByStatus['approved']['amount'] ?? 0),
            ],
            'awaiting' => [
                'income_transactions_pending' => (float) ($incomeByStatus['pending']['amount'] ?? 0),
                'cod_charges_on_pending_cashouts' => $isVendor ? 0.0 : $codIncome['pending'],
                'expense_transactions_pending' => (float) ($expenseByStatus['pending']['amount'] ?? 0),
            ],
        ];
    }
}
