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
     * Inflows: income transactions on this method.
     * Outflows: expense transactions (incl. intercompany loans), COD cashouts,
     * staff advances, and salary payments on this method.
     */
    public function balanceFor(string $companyId, ?string $methodKey): ?float
    {
        if (! $methodKey) return null;

        $pm = PaymentMethod::where('company_id', $companyId)
            ->where('key', $methodKey)
            ->where('is_active', true)
            ->first();

        if (! $pm) return null;

        $income = (float) DB::table('transactions')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->where('type', 'income')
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

        // Daily cash entries are COD collection held in this method bucket
        // until paid out via COD cashout. New entries don't create
        // Transaction rows (so we sum them here); historical entries
        // linked to a Transaction are counted via the income subquery
        // above and skipped here to avoid double-counting.
        $dailyCash = (float) DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->where('payment_method', $methodKey)
            ->whereNull('transaction_id')
            ->sum('amount');

        $rowsWithLines = DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->whereNotNull('lines')
            ->whereNull('transaction_id')
            ->where('payment_method', '!=', $methodKey)
            ->select('lines')
            ->get();
        foreach ($rowsWithLines as $row) {
            $lines = is_string($row->lines) ? (json_decode($row->lines, true) ?: []) : (is_array($row->lines) ? $row->lines : []);
            foreach ($lines as $l) {
                if (($l['payment_method'] ?? null) === $methodKey) {
                    $dailyCash += (float) ($l['amount'] ?? 0);
                }
            }
        }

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

        return (float) $pm->opening_balance + $income + $dailyCash + $contraIn - $expense - $cod - $advances - $salary - $contraOut;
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
