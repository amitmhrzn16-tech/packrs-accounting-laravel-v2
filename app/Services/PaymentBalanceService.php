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

        return (float) $pm->opening_balance + $income - $expense - $cod - $advances - $salary;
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
