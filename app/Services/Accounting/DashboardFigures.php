<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\JournalLine;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind a company's dashboard, read from its chart of accounts.
 *
 * ─── WHERE THE FIGURES COME FROM ────────────────────────────────────────────
 * Two ledgers exist in this app and a company generally uses one of them:
 *
 *  - the double-entry journal, written by invoices, bills and payments;
 *  - the legacy `transactions` table, written by the expense-tracker flow.
 *
 * The journal is authoritative wherever it has postings, because it is the only
 * one that can answer a balance-sheet question. A company with no postings falls
 * back to `transactions` so its dashboard shows real figures instead of zeros —
 * which is what the previous dashboard did for every company, journal or not.
 *
 * The fallback is per-company and all-or-nothing, never a blend: mixing them
 * would double-count a company that has both, and "which ledger is this figure
 * from" is a question nobody should have to ask about a number on screen.
 * `source` on every payload says which one answered.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Amounts follow accounting sign conventions internally (debit positive) but are
 * returned the way a reader expects them: revenue and liabilities positive.
 */
class DashboardFigures
{
    /** Whether this company keeps its books in the double-entry journal. */
    public function usesJournal(string $companyId): bool
    {
        return JournalLine::whereIn(
            'journal_entry_id',
            DB::table('journal_entries')
                ->where('company_id', $companyId)
                ->where('is_posted', true)
                ->select('id'),
        )->exists();
    }

    /** The latest day with a posted entry in a range, or null when there is none. */
    public function postedTo(string $companyId, CarbonImmutable $from, CarbonImmutable $to): ?string
    {
        $last = DB::table('journal_entries')
            ->where('company_id', $companyId)
            ->where('is_posted', true)
            ->whereNull('deleted_at')
            ->whereDateFrom('entry_date', $from->toDateString())
            ->whereDateUpTo('entry_date', $to->toDateString())
            ->max('entry_date');

        return $last === null ? null : substr((string) $last, 0, 10);
    }

    /**
     * Revenue, expenses and the resulting profit for a date range.
     *
     * @return array{source: string, revenue: float, expenses: float, net: float, by_account: array}
     */
    public function profitAndLoss(string $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! $this->usesJournal($companyId)) {
            return $this->profitAndLossFromTransactions($companyId, $from, $to);
        }

        $rows = $this->accountTotals($companyId, $from, $to, ['income', 'expense']);

        $revenue = 0.0;
        $expenses = 0.0;
        $byAccount = [];

        foreach ($rows as $row) {
            // Income accounts carry a credit balance, so the raw debit-minus-
            // credit figure is negative; flip it so revenue reads positive.
            $amount = $row->type === 'income' ? -(float) $row->net : (float) $row->net;

            if ($amount == 0.0) {
                continue;
            }

            $row->type === 'income' ? $revenue += $amount : $expenses += $amount;

            $byAccount[] = [
                'code' => $row->code,
                'name' => $row->name_en,
                'type' => $row->type,
                'subtype' => $row->subtype,
                'amount' => round($amount, 2),
            ];
        }

        usort($byAccount, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return [
            'source' => 'journal',
            'revenue' => round($revenue, 2),
            'expenses' => round($expenses, 2),
            'net' => round($revenue - $expenses, 2),
            'by_account' => $byAccount,
        ];
    }

    /**
     * Assets, liabilities and equity as at a date.
     *
     * Balance-sheet figures have no meaning without a journal, so this returns
     * `available: false` rather than a fabricated zero when a company keeps its
     * books in `transactions` — a blank panel is honest, a zeroed one is not.
     */
    public function balanceSheet(string $companyId, CarbonImmutable $asAt): array
    {
        if (! $this->usesJournal($companyId)) {
            return [
                'source' => 'none',
                'available' => false,
                'reason' => 'This company records entries in the transactions ledger, '
                    .'which has no balance-sheet accounts.',
            ];
        }

        $rows = $this->accountTotals(
            $companyId,
            CarbonImmutable::create(1970, 1, 1),
            $asAt,
            ['asset', 'liability', 'equity'],
        );

        $totals = ['asset' => 0.0, 'liability' => 0.0, 'equity' => 0.0];
        $byAccount = [];

        foreach ($rows as $row) {
            // Liabilities and equity are credit-balance accounts; flip them so
            // "we owe 9,040" reads as a positive 9,040.
            $amount = $row->type === 'asset' ? (float) $row->net : -(float) $row->net;

            if ($amount == 0.0) {
                continue;
            }

            $totals[$row->type] += $amount;
            $byAccount[] = [
                'code' => $row->code,
                'name' => $row->name_en,
                'type' => $row->type,
                'subtype' => $row->subtype,
                'amount' => round($amount, 2),
            ];
        }

        return [
            'source' => 'journal',
            'available' => true,
            'assets' => round($totals['asset'], 2),
            'liabilities' => round($totals['liability'], 2),
            'equity' => round($totals['equity'], 2),
            // Retained profit is not posted to equity until year end, so assets
            // minus liabilities won't equal the equity accounts mid-year. The
            // difference is this period's result, and showing it beats leaving
            // the reader to wonder why the sheet doesn't balance.
            'retained_result' => round($totals['asset'] - $totals['liability'] - $totals['equity'], 2),
            'by_account' => $byAccount,
        ];
    }

    /**
     * Outstanding receivables or payables, taken from the control accounts the
     * chart of accounts marks as such rather than from a hardcoded code.
     *
     * `$controlType` is the value the templates use — `ar` or `ap` — not the
     * English word. Passing the wrong string silently returns a zero balance
     * rather than failing, so the constants below exist to stop that recurring.
     */
    public const CONTROL_RECEIVABLE = 'ar';

    public const CONTROL_PAYABLE = 'ap';

    public function controlBalance(string $companyId, string $controlType, CarbonImmutable $asAt): array
    {
        if (! $this->usesJournal($companyId)) {
            return ['source' => 'none', 'available' => false, 'balance' => 0.0];
        }

        $accounts = Account::where('company_id', $companyId)
            ->where('is_control', true)
            ->where('control_type', $controlType)
            ->pluck('id');

        if ($accounts->isEmpty()) {
            return ['source' => 'journal', 'available' => false, 'balance' => 0.0];
        }

        $net = (float) $this->lineQuery($companyId, CarbonImmutable::create(1970, 1, 1), $asAt)
            ->whereIn('journal_lines.account_id', $accounts)
            ->selectRaw('COALESCE(SUM(journal_lines.debit - journal_lines.credit), 0) as net')
            ->value('net');

        return [
            'source' => 'journal',
            'available' => true,
            // Receivable is a debit balance and reads positive as-is; payable is
            // a credit balance and needs flipping to read as "we owe this".
            'balance' => round($controlType === self::CONTROL_PAYABLE ? -$net : $net, 2),
        ];
    }

    /**
     * Spend by category, the one figure the legacy ledger answers well. Uses
     * the journal's expense accounts when available and `categories` otherwise,
     * so both kinds of company get a meaningful breakdown.
     */
    public function expenseBreakdown(string $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($this->usesJournal($companyId)) {
            $rows = $this->accountTotals($companyId, $from, $to, ['expense']);

            $items = [];
            foreach ($rows as $row) {
                if ((float) $row->net == 0.0) {
                    continue;
                }
                $items[] = ['label' => $row->name_en, 'amount' => round((float) $row->net, 2)];
            }
            usort($items, fn ($a, $b) => $b['amount'] <=> $a['amount']);

            return ['source' => 'journal', 'items' => $items];
        }

        $items = Transaction::where('transactions.company_id', $companyId)
            ->where('transactions.type', 'expense')
            // whereDate, not whereBetween: the column carries a time component
            // on some drivers, and a plain string comparison then excludes the
            // final day entirely.
            ->whereDateFrom('transactions.date', $from->toDateString())
            ->whereDateUpTo('transactions.date', $to->toDateString())
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->selectRaw("COALESCE(categories.name, 'Uncategorised') as label, SUM(transactions.amount) as amount")
            ->groupBy('label')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($r) => ['label' => $r->label, 'amount' => round((float) $r->amount, 2)])
            ->all();

        return ['source' => 'transactions', 'items' => $items];
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Per-account net movement over a range, for the given account types.
     *
     * @param  string[]  $types
     */
    private function accountTotals(string $companyId, CarbonImmutable $from, CarbonImmutable $to, array $types)
    {
        return $this->lineQuery($companyId, $from, $to)
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->whereIn('accounts.type', $types)
            ->groupBy('accounts.id', 'accounts.code', 'accounts.name_en', 'accounts.type', 'accounts.subtype')
            ->selectRaw(
                'accounts.code, accounts.name_en, accounts.type, accounts.subtype, '
                .'SUM(journal_lines.debit - journal_lines.credit) as net'
            )
            ->orderBy('accounts.code')
            ->get();
    }

    /**
     * Posted lines for a company in a date range.
     *
     * Drafts are excluded deliberately — a dashboard that counts them reports
     * money that hasn't happened. A reversed entry stays in, because the entry
     * that reverses it is here too and the two cancel out.
     */
    private function lineQuery(string $companyId, CarbonImmutable $from, CarbonImmutable $to)
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.is_posted', true)
            ->whereNull('journal_entries.deleted_at')
            // whereDate for the same reason as the transactions queries: a
            // range compared as raw strings loses the last day when the column
            // carries a time.
            ->whereDateFrom('journal_entries.entry_date', $from->toDateString())
            ->whereDateUpTo('journal_entries.entry_date', $to->toDateString());
    }

    private function profitAndLossFromTransactions(string $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = Transaction::where('company_id', $companyId)
            // See expenseBreakdown: whereDate survives a column that stores a
            // time alongside the date.
            ->whereDateFrom('date', $from->toDateString())
            ->whereDateUpTo('date', $to->toDateString())
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $revenue = round((float) ($rows['income'] ?? 0), 2);
        $expenses = round((float) ($rows['expense'] ?? 0), 2);

        return [
            'source' => 'transactions',
            'revenue' => $revenue,
            'expenses' => $expenses,
            'net' => round($revenue - $expenses, 2),
            'by_account' => [],
        ];
    }
}
