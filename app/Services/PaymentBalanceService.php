<?php

namespace App\Services;

use App\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;

class PaymentBalanceService
{
    /**
     * Returns null if the payment method is not registered for the company
     * (caller should skip the balance check). Otherwise returns the current
     * available balance: opening_balance + inflows - outflows.
     *
     * Inflows: income transactions, approved rider collections (held cash),
     * and contra-entry transfers landing in this method.
     * Outflows: expense transactions (incl. intercompany loans), approved
     * non-rider daily-cash entries (staff cash expenses), COD cashouts,
     * staff advances, salary payments, and contra-entry transfers leaving
     * this method.
     */
    public function balanceFor(string $companyId, ?string $methodKey): ?float
    {
        if (! $methodKey) return null;

        $pm = PaymentMethod::where('company_id', $companyId)
            ->where('key', $methodKey)
            ->where('is_active', true)
            ->first();

        if (! $pm) return null;

        // Skip income rows sourced from cod_cashouts. We started attaching
        // the cashout's payment_method to its income transaction so P&L /
        // reports can group COD service charges by the bucket the
        // customer paid into. But that money is *already* in the method
        // bucket via the daily collection that originally received it —
        // counting the linked income Transaction here would double-count
        // those funds. The cashout row itself debits cashout_amount via
        // the $cod sum further down, leaving the retained charges
        // implicitly in the bucket — which is the correct outcome.
        $income = (float) DB::table('transactions')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('type', 'income')
            ->where(function ($q) {
                $q->whereNull('source')->orWhere('source', '!=', 'cod_cashout');
            })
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
            ->sum('amount');

        // Daily cash entries split two ways by category:
        //   * `rider_collection` — COD held in this method bucket until paid
        //      out via COD cashout. INFLOW.
        //   * everything else (fuel, etc.) — staff cash expense paid out of
        //      this bucket. OUTFLOW.
        // Pending/rejected rows haven't moved money either way. Rows linked
        // to a Transaction are already counted via the income/expense sums
        // above, so skip them here to avoid double-counting.
        [$dailyCashIn, $dailyCashOut] = $this->dailyCashSplit($companyId, $methodKey);

        $cod = (float) DB::table('cod_cashouts')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->sum('cashout_amount');

        $advances = (float) DB::table('advance_payments')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->sum('amount');

        $salary = (float) DB::table('salary_payments')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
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

        return (float) $pm->opening_balance + $income + $dailyCashIn + $contraIn - $expense - $dailyCashOut - $cod - $advances - $salary - $contraOut;
    }

    /**
     * Returns [inflow, outflow] for daily_cash_payments hitting $methodKey.
     * Splits by category (rider_collection = inflow, other = outflow) and
     * counts only approved rows. Mixed rows (with a `lines` array) are
     * decomposed by line.payment_method.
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
            $isRider = ($row->category ?? null) === 'rider_collection';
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

            if ($contribution <= 0) continue;

            if ($isRider) {
                $in += $contribution;
            } else {
                $out += $contribution;
            }
        }

        return [$in, $out];
    }

    public function assertSufficient(string $companyId, ?string $methodKey, float $amount): void
    {
        $balance = $this->balanceFor($companyId, $methodKey);

        if ($balance === null) {
            return; // unregistered method — skip check
        }

        if ($amount > $balance + 0.001) {
            abort(
                response()->json([
                    'message' => "Insufficient balance in payment method. Available: {$balance}, required: {$amount}.",
                    'balance' => $balance,
                    'required' => $amount,
                ], 422)
            );
        }
    }
}
