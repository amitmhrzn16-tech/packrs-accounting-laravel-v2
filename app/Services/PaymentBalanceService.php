<?php

namespace App\Services;

use App\Models\BankTransaction;
use App\Models\PaymentMethod;
use App\Services\Ncm\NcmTransferBooks;
use Illuminate\Support\Facades\DB;

class PaymentBalanceService
{
    /**
     * Returns null if the payment method is not registered for the company
     * (caller should skip the balance check). Otherwise returns the current
     * available balance: opening_balance + inflows - outflows. Pending COD
     * cashouts are NOT subtracted — only completed cashouts move money out
     * of this bucket. The pending obligation is reported separately via
     * breakdownFor()['pending_out'] for display, but it does not reduce the
     * spendable balance.
     *
     * Inflows: income transactions, cod_collection transactions (custodial
     * cash a rider handed in on a vendor's behalf), approved rider
     * daily-cash entries (legacy storage, kept for backwards compat), and
     * contra-entry transfers landing in this method.
     * Outflows: expense transactions (incl. intercompany loans), approved
     * non-rider daily-cash entries (staff cash expenses), completed COD
     * cashouts (cashout_amount paid to vendor — charges retained stay
     * implicitly in this bucket as channel earnings), staff advances,
     * salary payments, and contra-entry transfers leaving this method.
     *
     * For callers that want the approved-only balance and the pending
     * obligation separately, use breakdownFor() instead.
     */
    public function balanceFor(string $companyId, ?string $methodKey): ?float
    {
        $b = $this->breakdownFor($companyId, $methodKey);

        return $b ? $b['available'] : null;
    }

    /**
     * Returns ['approved_balance', 'pending_out', 'available'] (or null).
     * `approved_balance` is the current settled position counting only
     * completed cashouts as outflows. `pending_out` is the sum of cashouts
     * earmarked but not yet paid — reported for display only. `available`
     * equals `approved_balance` (pending cashouts are NOT deducted) and is
     * what transfers are checked against — it equals balanceFor().
     */
    public function breakdownFor(string $companyId, ?string $methodKey): ?array
    {
        if (! $methodKey) {
            return null;
        }

        $pm = PaymentMethod::where('company_id', $companyId)
            ->where('key', $methodKey)
            ->where('is_active', true)
            ->first();

        if (! $pm) {
            return null;
        }

        // Skip cod_cashout-sourced income: the charges are already retained
        // in the bucket via the cod_collection inflow minus cashout_amount
        // outflow gap, so counting the mirrored "Delivery charges" income
        // here too would double-count. The income row still lives on P&L
        // queries that look at transactions directly.
        $income = (float) DB::table('transactions')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('type', 'income')
            ->where(function ($q) {
                $q->whereNull('source')->orWhere('source', '!=', 'cod_cashout');
            })
            ->where($this->ncmEntryApproved(...))
            ->sum('amount');

        // Rider COD collections — custodial cash physically held in this
        // bucket on behalf of a vendor, awaiting cashout. Excluded from P&L
        // (type != 'income') but counted as a channel inflow.
        $codCollection = (float) DB::table('transactions')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('type', 'cod_collection')
            ->sum('amount');

        // Skip transactions sourced from cod_cashouts to avoid double-
        // counting them — the cashout is already debited via the
        // cod_cashouts table sum below.
        $expense = (float) DB::table('transactions')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('type', 'expense')
            ->where(function ($q) {
                $q->whereNull('source')->orWhere('source', '!=', 'cod_cashout');
            })
            ->where($this->ncmEntryApproved(...))
            ->sum('amount');

        // Daily cash entries split two ways by category (see
        // isInflowCategory below for the full list):
        //   INFLOW  — `rider_collection`, `cod_collection` (or "COD
        //             collection" — production data carries both
        //             spellings; we normalise on read).
        //   OUTFLOW — everything else (fuel, office expense, etc.).
        // Pending/rejected rows haven't moved money either way. Rows linked
        // to a Transaction are already counted via the income/expense sums
        // above, so skip them here to avoid double-counting.
        [$dailyCashIn, $dailyCashOut] = $this->dailyCashSplit($companyId, $methodKey);

        // Split cashouts by status so callers can show "approved balance"
        // separately from "pending obligations". Pending cashouts haven't
        // physically moved money yet, so they do NOT reduce the available
        // balance — `pending_out` is reported for display only. Only
        // completed cashouts are subtracted. Rejected cashouts are dropped
        // entirely (the money never left).
        //
        // Only the Net (cashout_amount) is subtracted — that's what the
        // vendor receives. The charges deducted from the COD are retained
        // in this bucket as the channel's earnings; they live on the
        // cod_cashouts row itself rather than a duplicate Transaction, so
        // there's nothing to add back here.
        $codCompleted = (float) DB::table('cod_cashouts')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('status', 'completed')
            ->sum('cashout_amount');

        $codPending = (float) DB::table('cod_cashouts')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('status', 'pending')
            ->sum('cashout_amount');

        // Split cashouts store per-method amounts in payment_lines with a
        // top-level payment_method of 'mixed'; add this method's share. As
        // above, only completed rows reduce the balance — pending is display.
        $mixedRows = DB::table('cod_cashouts')
            ->where('company_id', $companyId)
            ->where('payment_method', 'mixed')
            ->whereIn('status', ['completed', 'pending'])
            ->select('status', 'payment_lines')
            ->get();
        foreach ($mixedRows as $row) {
            $lines = is_string($row->payment_lines)
                ? (json_decode($row->payment_lines, true) ?: [])
                : (is_array($row->payment_lines) ? $row->payment_lines : []);
            $share = 0.0;
            foreach ($lines as $l) {
                if ((string) ($l['payment_method'] ?? '') === $methodKey) {
                    $share += (float) ($l['amount'] ?? 0);
                }
            }
            if ($share <= 0) {
                continue;
            }
            if ($row->status === 'completed') {
                $codCompleted += $share;
            } else {
                $codPending += $share;
            }
        }

        // A cancelled advance was never handed over, so the cash never left
        // this bucket. Subtracting it anyway made the balance read low by the
        // amount of every advance anyone had ever cancelled, and the shortfall
        // only ever surfaced as a cashout being refused.
        //
        // `pending` and `partial` DO come out: on an advance those mean the
        // money is with the staff member and not yet recovered. Recovery comes
        // back implicitly — it is deducted from the salary paid later — so
        // there is nothing to add back here.
        $advances = (float) DB::table('advance_payments')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('status', '!=', 'cancelled')
            ->sum('amount');

        // Only a salary actually paid has left the bucket. A `pending` run is
        // a figure someone has drafted and a `cancelled` one never happened;
        // counting either spent money that is still there. This is the same
        // rule the P&L already applies to salaries.
        $salary = (float) DB::table('salary_payments')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('status', 'paid')
            ->sum('net_amount');

        // Contra entries move money between method buckets — outflow on the
        // `from_method` side, inflow on the `to_method` side. Skipping these
        // makes the Contra Entries page show stale balances and falsely flag
        // valid transfers as "exceeds available balance".
        $contraIn = (float) DB::table('contra_entries')
            ->where('company_id', $companyId)
            ->where('to_method', $methodKey)
            ->sum('amount');

        $contraOut = (float) DB::table('contra_entries')
            ->where('company_id', $companyId)
            ->where('from_method', $methodKey)
            ->sum('amount');

        // Loans borrowed land cash IN the received-into method; loan/payable
        // repayments take cash OUT of the paid-from method. Cancelled loans
        // never moved money.
        $loanIn = (float) DB::table('liability_entries')
            ->where('company_id', $companyId)
            ->where('type', 'loan_borrowed')
            ->where('status', '!=', 'cancelled')
            ->where('payment_method', $methodKey)
            ->sum('amount');

        // Each (partial) repayment takes cash out of the method it was paid
        // from — read the child rows so a split settlement debits each channel.
        $liabilityRepaid = (float) DB::table('liability_repayments')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->sum('amount');

        $approved = (float) $pm->opening_balance + $income + $codCollection + $dailyCashIn + $contraIn + $loanIn
            - $expense - $dailyCashOut - $codCompleted - $advances - $salary - $contraOut - $liabilityRepaid;

        return [
            'approved_balance' => round($approved, 2),
            'pending_out' => round($codPending, 2),
            'available' => round($approved, 2),
            // Every figure that made the total, so a balance somebody disputes
            // can be checked line by line instead of argued about. A refusal
            // that only says "insufficient" leaves the person holding the cash
            // with no way to find which number is wrong.
            'components' => [
                'opening_balance' => round((float) $pm->opening_balance, 2),
                'income' => round($income, 2),
                'cod_collection' => round($codCollection, 2),
                'daily_cash_in' => round($dailyCashIn, 2),
                'contra_in' => round($contraIn, 2),
                'loans_received' => round($loanIn, 2),
                'expense' => round(-$expense, 2),
                'daily_cash_out' => round(-$dailyCashOut, 2),
                'cashouts_paid' => round(-$codCompleted, 2),
                'advances' => round(-$advances, 2),
                'salaries_paid' => round(-$salary, 2),
                'contra_out' => round(-$contraOut, 2),
                'loan_repayments' => round(-$liabilityRepaid, 2),
            ],
        ];
    }

    /**
     * An NCM transfer entered automatically is two halves of one bank credit:
     * the COD as daily cash, which counts once approved, and NCM's charges as
     * an expense, which would count at once. Counted at different moments the
     * bank reads low by the charges of every transfer still waiting, and a
     * vendor's cashout is refused for money that is there. So both halves wait
     * for approval.
     */
    private function ncmEntryApproved($q): void
    {
        $q->whereNull('source')
            ->orWhere('source', '!=', NcmTransferBooks::SOURCE)
            ->orWhere('status', 'approved');
    }

    /**
     * Returns [inflow, outflow] for daily_cash_payments hitting $methodKey.
     * Splits by category (see isInflowCategory) and counts only approved
     * rows. Mixed rows (with a `lines` array) are decomposed by
     * line.payment_method.
     */
    private function dailyCashSplit(string $companyId, string $methodKey): array
    {
        $in = 0.0;
        $out = 0.0;

        $rows = DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->where('status', 'approved')
            ->whereNull('transaction_id')
            ->select('amount', 'category', 'payment_method', 'lines')
            ->get();

        foreach ($rows as $row) {
            $isInflow = $this->isInflowCategory($row->category ?? null);
            $lines = is_string($row->lines)
                ? (json_decode($row->lines, true) ?: [])
                : (is_array($row->lines) ? $row->lines : []);

            $contribution = 0.0;
            if (! empty($lines)) {
                foreach ($lines as $l) {
                    if (($l['payment_method'] ?? null) === $methodKey) {
                        $contribution += (float) ($l['amount'] ?? 0);
                    }
                }
            } elseif (($row->payment_method ?? null) === $methodKey) {
                $contribution = (float) $row->amount;
            }

            if ($contribution <= 0) {
                continue;
            }

            if ($isInflow) {
                $in += $contribution;
            } else {
                $out += $contribution;
            }
        }

        return [$in, $out];
    }

    /**
     * True if a daily_cash_payments category represents money coming INTO
     * the company (rider/COD cash deposited into the named payment method),
     * not money going out (fuel/office expense paid from that method).
     *
     * Production data carries both `cod_collection` and `"COD collection"`
     * (with a space and capitalised C); normalisation here keeps the
     * classifier agnostic to that. NULL/empty category defaults to OUTFLOW
     * — the safer side, matching the historical behaviour of the form
     * which defaulted new lines to `fuel`.
     *
     * Production audit at the time of the fix:
     *   368 rows "COD collection"  (inflow, 13,601,755 NPR — was being subtracted)
     *   187 rows "rider_collection" (inflow, 3,421,464 NPR — already added)
     *     1 row  "fuel"             (outflow, 20,120 NPR)
     */
    private function isInflowCategory(?string $category): bool
    {
        if ($category === null || $category === '') {
            return false;
        }
        $normalized = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', $category));

        return in_array($normalized, ['rider_collection', 'cod_collection'], true);
    }

    public function assertSufficient(string $companyId, ?string $methodKey, float $amount): void
    {
        $b = $this->breakdownFor($companyId, $methodKey);

        if ($b === null) {
            return; // unregistered method — skip check
        }

        if ($amount > $b['available'] + 0.001) {
            // Name the method and show the working. The old message gave two
            // numbers and no way to tell which of a dozen inputs produced the
            // smaller one, so a balance that looked wrong stayed wrong.
            $workings = collect($b['components'])
                ->filter(fn ($v) => abs($v) > 0.001)
                ->map(fn ($v, $k) => str_replace('_', ' ', $k).' '.number_format($v, 2))
                ->implode(', ');

            $msg = 'Insufficient balance in '.$methodKey.'. Available: '
                .number_format($b['available'], 2).', required: '.number_format($amount, 2).'.'
                .($workings !== '' ? ' Made up of: '.$workings.'.' : '');

            abort(
                response()->json([
                    'message' => $msg,
                    'payment_method' => $methodKey,
                    'balance' => $b['available'],
                    'approved_balance' => $b['approved_balance'],
                    'pending_out' => $b['pending_out'],
                    'components' => $b['components'],
                    'required' => $amount,
                ], 422)
            );
        }
    }

    /**
     * The balance on the newest statement line that carries one. Some banks'
     * alerts do not, and those lines are stored with a balance of nought.
     *
     * @return array{balance: float, date: string}|null
     */
    public function bankSays(string $companyId, ?string $bankAccountId): ?array
    {
        $line = $bankAccountId === null ? null : BankTransaction::where('company_id', $companyId)
            ->where('bank_account_id', $bankAccountId)
            ->where('balance', '!=', 0)
            ->orderByDesc('date')->orderByDesc('created_at')->orderByDesc('id')
            ->first(['date', 'balance']);

        return $line ? ['balance' => (float) $line->balance, 'date' => $line->date->toDateString()] : null;
    }
}
