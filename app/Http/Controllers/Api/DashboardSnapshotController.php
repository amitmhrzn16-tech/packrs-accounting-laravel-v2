<?php

namespace App\Http\Controllers\Api;

use App\Models\Attendance;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Bill;
use App\Models\CodCashout;
use App\Models\ContraEntry;
use App\Models\Invoice;
use App\Models\SalaryPayment;
use App\Models\Staff;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Returns the Accounting snapshot consumed by the Master Dashboard at
 * GET /api/dashboard/snapshot (gated by DashboardTokenMiddleware).
 *
 * All queries are auto-scoped to the bound company by the BelongsToCompany
 * trait on each model. The shape matches the contract in the Master
 * Dashboard's MockSnapshotAggregator::fakeData('accounting').
 */
class DashboardSnapshotController extends Controller
{
    public function __invoke()
    {
        $monthStart = Carbon::now()->startOfMonth();
        $monthEnd = Carbon::now()->endOfMonth();
        $today = Carbon::now();

        $revenue = $this->revenueMtd($monthStart, $today);
        $expensesOpex = $this->billsMtd($monthStart, $today);
        $expensesPayroll = $this->payrollMtd($monthStart, $today);
        $expenses = $expensesOpex + $expensesPayroll;
        $netProfit = $revenue - $expenses;
        $netMargin = $revenue > 0 ? round(($netProfit / $revenue) * 100, 1) : 0;

        return response()->json([
            'health' => $this->deriveHealth(),
            'last_sync_at' => $today->toIso8601String(),
            'kpis' => [
                ['label' => 'Revenue (MTD)',        'value' => (int) $revenue,  'unit' => 'NPR', 'delta_pct' => $this->revenueDelta($monthStart)],
                ['label' => 'Outstanding Invoices', 'value' => $this->outstandingInvoiceCount(), 'hint' => 'Awaiting payment'],
                ['label' => 'Expenses (MTD)',       'value' => (int) $expenses, 'unit' => 'NPR'],
                ['label' => 'Net Margin',           'value' => (string) $netMargin, 'unit' => '%', 'hint' => 'Net profit / revenue'],
            ],
            'open_tasks' => $this->openTasksFromOverdueInvoices(),
            'recent_activity' => $this->recentActivity(),
            'report' => [
                'period' => $today->format('F Y').' (MTD)',
                'currency' => 'NPR',
                'income' => $this->incomeBreakdown($monthStart, $today),
                'cod_cashout' => $this->codSummary($monthStart, $today),
                'contra_entries' => $this->contraEntriesRecent(),
                'pnl' => $this->profitAndLoss($revenue, $expensesOpex, $expensesPayroll, $netProfit),
                'invoices' => $this->invoiceBuckets($monthStart, $today),
                'expense_categories' => $this->expensesByCategory($expensesOpex, $expensesPayroll, $expenses),
                'bank_reconciliation' => $this->bankReconciliation(),
                'hr' => $this->hrReport($monthStart, $today),
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────
    //  Bank reconciliation
    // ─────────────────────────────────────────────────────────────────

    protected function bankReconciliation(): array
    {
        $accounts = BankAccount::query()->orderBy('bank_name')->orderBy('account_name')->get();

        $latestByAccount = BankReconciliation::query()
            ->select('bank_account_id', DB::raw('MAX(reconciliation_date) as max_date'))
            ->groupBy('bank_account_id')
            ->get()
            ->keyBy('bank_account_id');

        $latestRecons = BankReconciliation::query()
            ->whereIn('bank_account_id', $accounts->pluck('id'))
            ->whereIn(DB::raw('CONCAT(bank_account_id, ":", reconciliation_date)'),
                $latestByAccount->map(fn ($r) => $r->bank_account_id.':'.$r->max_date)->values())
            ->get()
            ->keyBy('bank_account_id');

        $accountsOut = $accounts->map(function (BankAccount $a) use ($latestRecons) {
            $r = $latestRecons[$a->id] ?? null;

            return [
                'account_id' => $a->id,
                'bank' => $a->bank_name,
                'account_name' => $a->account_name,
                'account_number' => $a->account_number,
                'book_balance' => $r ? (int) $r->book_balance : (int) $a->opening_balance,
                'statement_balance' => $r ? (int) $r->statement_balance : null,
                'difference' => $r ? (int) $r->difference : null,
                'last_reconciled' => $r?->reconciliation_date?->toDateString(),
                'status' => $r?->status ?? 'never_reconciled',
            ];
        })->all();

        $recent = BankReconciliation::query()
            ->with('bankAccount')
            ->orderByDesc('reconciliation_date')
            ->limit(10)
            ->get()
            ->map(fn (BankReconciliation $r) => [
                'date' => $r->reconciliation_date?->toDateString(),
                'bank' => $r->bankAccount?->bank_name,
                'account_name' => $r->bankAccount?->account_name,
                'statement_balance' => (int) $r->statement_balance,
                'book_balance' => (int) $r->book_balance,
                'difference' => (int) $r->difference,
                'status' => $r->status,
            ])->all();

        $unreconciled = collect($accountsOut)->where('status', '!=', 'reconciled')->count();
        $totalDiff = (int) abs(collect($accountsOut)->sum(fn ($a) => $a['difference'] ?? 0));

        return [
            'summary' => [
                'accounts' => count($accountsOut),
                'unreconciled' => $unreconciled,
                'total_abs_difference' => $totalDiff,
                'last_reconciled_overall' => collect($accountsOut)->pluck('last_reconciled')->filter()->max(),
            ],
            'accounts' => $accountsOut,
            'recent' => $recent,
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    //  Top-level
    // ─────────────────────────────────────────────────────────────────

    /**
     * Today on the company's clock, not the server's.
     *
     * `due_date` and an attendance `date` are local calendar days, and
     * config('app.timezone') is UTC while a company defaults to
     * Asia/Kathmandu. Asking Carbon::today() made an invoice overdue five and
     * three quarter hours early, and showed yesterday's attendance under
     * today's heading, for the first hours of every Nepali day.
     *
     * One accessor rather than the five scattered calls it replaces, so none
     * of them can drift back.
     */
    protected function today(): Carbon
    {
        return app('currentCompany')->today();
    }

    protected function deriveHealth(): string
    {
        $today = $this->today();
        $overdueOld = Invoice::query()
            ->whereIn('status', ['sent', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->where('due_date', '<', $today->copy()->subDays(7))
            ->count();
        if ($overdueOld > 0) {
            return 'red';
        }

        $overdueAny = Invoice::query()
            ->whereIn('status', ['sent', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->where('due_date', '<', $today)
            ->count();
        if ($overdueAny > 0) {
            return 'yellow';
        }

        return 'green';
    }

    protected function revenueMtd(Carbon $start, Carbon $end): float
    {
        return (float) Invoice::query()
            ->whereNotIn('status', ['draft', 'voided'])
            ->whereBetween('issue_date', [$start, $end])
            ->sum('total');
    }

    protected function billsMtd(Carbon $start, Carbon $end): float
    {
        return (float) Bill::query()
            ->whereNotIn('status', ['draft', 'voided'])
            ->whereBetween('bill_date', [$start, $end])
            ->sum('total');
    }

    protected function payrollMtd(Carbon $start, Carbon $end): float
    {
        return (float) SalaryPayment::query()
            ->where('status', 'paid')
            ->whereBetween('paid_date', [$start, $end])
            ->sum('net_amount');
    }

    protected function revenueDelta(Carbon $monthStart): float
    {
        $prevStart = $monthStart->copy()->subMonth()->startOfMonth();
        $prevEnd = $monthStart->copy()->subDay();
        $prev = (float) Invoice::query()
            ->whereNotIn('status', ['draft', 'voided'])
            ->whereBetween('issue_date', [$prevStart, $prevEnd])
            ->sum('total');
        $curr = $this->revenueMtd($monthStart, Carbon::now());
        if ($prev <= 0) {
            return 0.0;
        }

        return round((($curr - $prev) / $prev) * 100, 1);
    }

    protected function outstandingInvoiceCount(): int
    {
        return Invoice::query()
            ->whereIn('status', ['sent', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->count();
    }

    // ─────────────────────────────────────────────────────────────────
    //  Tasks (stand-in: overdue receivables that need follow-up)
    //  & Activity (Spatie ActivityLog)
    // ─────────────────────────────────────────────────────────────────

    protected function openTasksFromOverdueInvoices(): array
    {
        return Invoice::query()
            ->whereIn('status', ['sent', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->where('due_date', '<=', $this->today())
            ->orderBy('due_date')
            ->limit(15)
            ->get()
            ->map(fn (Invoice $i) => [
                'id' => 'inv-'.$i->id,
                'title' => "Follow up on overdue invoice {$i->invoice_no}",
                'priority' => $i->due_date->lt($this->today()->subDays(7)) ? 'urgent' : 'high',
                'owner' => null,
                'due_at' => $i->due_date?->toIso8601String(),
                'source_url' => url("/invoices/{$i->id}"),
            ])->all();
    }

    protected function recentActivity(): array
    {
        return Activity::query()
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (Activity $a) => [
                'ts' => $a->created_at?->toIso8601String(),
                'verb' => $a->event ?? $a->description ?? 'updated',
                'object' => (string) ($a->description ?? ''),
                'actor' => $a->causer?->name ?? null,
                'source_url' => null,
            ])->all();
    }

    // ─────────────────────────────────────────────────────────────────
    //  Income breakdown (by invoice_type)
    // ─────────────────────────────────────────────────────────────────

    protected function incomeBreakdown(Carbon $start, Carbon $end): array
    {
        $rows = Invoice::query()
            ->whereNotIn('status', ['draft', 'voided'])
            ->whereBetween('issue_date', [$start, $end])
            ->select('invoice_type as source', DB::raw('COUNT(*) as count'), DB::raw('SUM(total) as amount'))
            ->groupBy('invoice_type')
            ->orderByDesc('amount')
            ->get();

        return [
            'total' => (int) $rows->sum('amount'),
            'sources' => $rows->map(fn ($r) => [
                'source' => (string) ($r->source ?? 'Uncategorised'),
                'count' => (int) $r->count,
                'amount' => (int) $r->amount,
            ])->all(),
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    //  COD cashout
    // ─────────────────────────────────────────────────────────────────

    protected function codSummary(Carbon $start, Carbon $end): array
    {
        $pending = CodCashout::query()->where('status', 'pending')
            ->selectRaw('COUNT(*) c, SUM(cashout_amount) s')->first();
        $approved = CodCashout::query()->where('status', 'approved')
            ->selectRaw('COUNT(*) c, SUM(cashout_amount) s')->first();
        $paidMtd = CodCashout::query()->where('status', 'paid')
            ->whereBetween('approved_at', [$start, $end])
            ->selectRaw('COUNT(*) c, SUM(cashout_amount) s')->first();

        $recent = CodCashout::query()
            ->where('status', 'paid')
            ->orderByDesc('approved_at')
            ->limit(10)
            ->get()
            ->map(fn (CodCashout $s) => [
                'date' => optional($s->approved_at ?? $s->date)->toDateTimeString(),
                'merchant' => $s->vendor_name,
                'amount' => (int) $s->cashout_amount,
                'ref' => $s->reference_no,
                'method' => $s->payment_method ?? 'Bank Transfer',
                'status' => $s->status,
            ])->all();

        return [
            'pending' => ['count' => (int) ($pending->c ?? 0),   'amount' => (int) ($pending->s ?? 0)],
            'ready_to_settle' => ['count' => (int) ($approved->c ?? 0),  'amount' => (int) ($approved->s ?? 0)],
            'settled_mtd' => ['count' => (int) ($paidMtd->c ?? 0),   'amount' => (int) ($paidMtd->s ?? 0)],
            'recent_settlements' => $recent,
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    //  Contra entries (last 20)
    // ─────────────────────────────────────────────────────────────────

    protected function contraEntriesRecent(): array
    {
        return ContraEntry::query()
            ->with(['fromAccount', 'toAccount'])
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn (ContraEntry $e) => [
                'date' => $e->date?->toDateString(),
                'from' => $e->fromAccount->name ?? $e->from_method ?? '(unknown)',
                'to' => $e->toAccount->name ?? $e->to_method ?? '(unknown)',
                'amount' => (int) $e->amount,
                'ref' => $e->reference,
                'note' => $e->notes ?? '',
            ])->all();
    }

    // ─────────────────────────────────────────────────────────────────
    //  P&L (simple version derived from MTD totals)
    //  TODO: replace with ReportController::profitLoss for accrual accuracy.
    // ─────────────────────────────────────────────────────────────────

    protected function profitAndLoss(float $revenue, float $opex, float $payroll, float $net): array
    {
        // Cost-of-sales requires line-level item categorisation; left at 0
        // until the team wires it. P&L still balances: rev - opex - payroll = net.
        $cos = 0;
        $grossProfit = $revenue - $cos;

        return [
            ['label' => 'Gross Revenue',      'value' => (int) $revenue],
            ['label' => 'Cost of Sales',      'value' => -$cos],
            ['label' => 'Gross Profit',       'value' => (int) $grossProfit, 'emphasis' => true],
            ['label' => 'Operating Expenses', 'value' => -(int) $opex],
            ['label' => 'Payroll & Benefits', 'value' => -(int) $payroll],
            ['label' => 'Net Profit',         'value' => (int) $net, 'emphasis' => true],
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    //  Invoice buckets
    // ─────────────────────────────────────────────────────────────────

    protected function invoiceBuckets(Carbon $start, Carbon $end): array
    {
        $paid = Invoice::query()
            ->where('status', 'paid')
            ->whereBetween('issue_date', [$start, $end])
            ->selectRaw('COUNT(*) c, SUM(total) s')->first();

        $outstanding = Invoice::query()
            ->whereIn('status', ['sent', 'partial'])
            ->where('balance', '>', 0)
            ->where('due_date', '>=', $this->today())
            ->selectRaw('COUNT(*) c, SUM(balance) s')->first();

        $overdue = Invoice::query()
            ->whereIn('status', ['sent', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->where('due_date', '<', $this->today())
            ->selectRaw('COUNT(*) c, SUM(balance) s')->first();

        return [
            'paid' => ['count' => (int) ($paid->c ?? 0),        'amount' => (int) ($paid->s ?? 0)],
            'outstanding' => ['count' => (int) ($outstanding->c ?? 0), 'amount' => (int) ($outstanding->s ?? 0)],
            'overdue' => ['count' => (int) ($overdue->c ?? 0),     'amount' => (int) ($overdue->s ?? 0)],
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    //  Expense categories (simple two-bucket split; refine if needed)
    // ─────────────────────────────────────────────────────────────────

    protected function expensesByCategory(float $opex, float $payroll, float $total): array
    {
        $pct = fn (float $n) => $total > 0 ? round(($n / $total) * 100, 1) : 0;

        return [
            ['label' => 'Salaries & Benefits', 'value' => (int) $payroll, 'pct' => $pct($payroll)],
            ['label' => 'Operating Expenses',  'value' => (int) $opex,    'pct' => $pct($opex)],
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    //  HR report
    // ─────────────────────────────────────────────────────────────────

    protected function hrReport(Carbon $start, Carbon $end): array
    {
        $totalHc = Staff::query()->where('is_active', true)->count();
        $newHc = Staff::query()->whereBetween('join_date', [$start, $end])->count();

        $payroll = SalaryPayment::query()
            ->where('status', 'paid')
            ->whereBetween('paid_date', [$start, $end])
            ->selectRaw('SUM(base_salary + bonus) as gross, SUM(deductions) as deductions, SUM(net_amount) as net, COUNT(*) as cnt')
            ->first();

        $byDept = SalaryPayment::query()
            ->join('staff', 'staff.id', '=', 'salary_payments.staff_id')
            ->where('salary_payments.status', 'paid')
            ->whereBetween('salary_payments.paid_date', [$start, $end])
            ->selectRaw('staff.position as dept, COUNT(*) as headcount, SUM(salary_payments.net_amount) as cost, AVG(salary_payments.net_amount) as avg')
            ->groupBy('staff.position')
            ->orderByDesc('cost')
            ->get();

        $recentPayruns = SalaryPayment::query()
            ->where('status', 'paid')
            ->selectRaw('month, SUM(base_salary + bonus) as gross, SUM(net_amount) as net, COUNT(*) as cnt, MAX(paid_date) as paid_date')
            ->groupBy('month')
            ->orderByDesc('month')
            ->limit(3)
            ->get()
            ->map(fn ($r) => [
                'date' => optional(Carbon::parse($r->paid_date))->toDateString(),
                'period' => $r->month,
                'gross' => (int) $r->gross,
                'net' => (int) $r->net,
                'employees' => (int) $r->cnt,
                'status' => 'paid',
            ])->all();

        $topComp = SalaryPayment::query()
            ->join('staff', 'staff.id', '=', 'salary_payments.staff_id')
            ->where('salary_payments.status', 'paid')
            ->whereBetween('salary_payments.paid_date', [$start, $end])
            ->select(
                'staff.id as employee_id',
                'staff.name',
                'staff.position as role',
                'staff.position as dept',
                DB::raw('(salary_payments.base_salary + salary_payments.bonus) as gross'),
                'salary_payments.deductions as tds',
                'salary_payments.net_amount as net',
            )
            ->orderByDesc('gross')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'employee_id' => 'EMP-'.str_pad((string) $r->employee_id, 3, '0', STR_PAD_LEFT),
                'name' => $r->name,
                'role' => $r->role,
                'dept' => $r->dept,
                'gross' => (int) $r->gross,
                'tds' => (int) $r->tds,
                'net' => (int) $r->net,
            ])->all();

        $todayDate = $this->today();
        $att = Attendance::query()
            ->whereDateOn('date', $todayDate)
            ->select('status', DB::raw('COUNT(*) as c'))
            ->groupBy('status')
            ->pluck('c', 'status');

        $avgAttCnt = Attendance::query()
            ->whereBetween('date', [$start, $end])
            ->count();
        $presentAttCnt = Attendance::query()
            ->whereBetween('date', [$start, $end])
            ->where('status', 'present')
            ->count();
        $avgPct = $avgAttCnt > 0 ? round(($presentAttCnt / $avgAttCnt) * 100, 1) : 0;

        return [
            'headcount' => [
                'total' => $totalHc,
                'full_time' => $totalHc, // TODO: split FT/PT/Contract once Staff has employment_type
                'part_time' => 0,
                'contract' => 0,
                'new_this_month' => $newHc,
                'exits_this_month' => 0,        // TODO: requires terminated_at on Staff
            ],
            'payroll_summary' => [
                'gross_payroll' => (int) ($payroll->gross ?? 0),
                'tds_withheld' => 0, // TODO: requires TDS column on salary_payments
                'pf_contribution' => 0, // TODO: requires PF column
                'cit_contribution' => 0, // TODO: requires CIT column
                'net_payout' => (int) ($payroll->net ?? 0),
                'next_payrun_at' => $end->copy()->endOfMonth()->toDateString(),
            ],
            'by_department' => $byDept->map(fn ($r) => [
                'dept' => $r->dept ?? 'Unassigned',
                'headcount' => (int) $r->headcount,
                'cost' => (int) $r->cost,
                'avg' => (int) $r->avg,
            ])->all(),
            'recent_payruns' => $recentPayruns,
            'top_compensation' => $topComp,
            'leave_balance' => [], // TODO: requires leave_balances table
            'attendance' => [
                'present_today' => (int) ($att['present'] ?? 0),
                'absent_today' => (int) ($att['absent'] ?? 0),
                'on_leave_today' => (int) (($att['leave'] ?? 0) + ($att['on_leave'] ?? 0)),
                'avg_attendance_pct' => $avgPct,
            ],
        ];
    }
}
