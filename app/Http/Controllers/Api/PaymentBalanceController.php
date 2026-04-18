<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethodBalance;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentBalanceController extends Controller
{
    /**
     * List payment method balances with calculated current balance.
     * Current balance = opening_balance + income_from_transactions - expenses_from_transactions
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'payment_method' => 'nullable|string|max:100',
        ]);

        $query = PaymentMethodBalance::where('company_id', $companyId);

        if (!empty($validated['payment_method'])) {
            $query->where('payment_method', $validated['payment_method']);
        }

        $balances = $query->get();

        // Calculate current balance for each payment method
        $result = $balances->map(function ($balance) use ($companyId) {
            $transactions = Transaction::where('company_id', $companyId)
                ->where('payment_method', $balance->payment_method)
                ->where('status', '!=', 'rejected')
                ->get();

            $income = $transactions
                ->where('type', 'income')
                ->sum('amount');

            $expense = $transactions
                ->where('type', 'expense')
                ->sum('amount');

            $currentBalance = $balance->opening_balance + $income - $expense;

            return [
                'id' => $balance->id,
                'company_id' => $balance->company_id,
                'payment_method' => $balance->payment_method,
                'opening_balance' => (float) $balance->opening_balance,
                'current_balance' => (float) $currentBalance,
                'total_income' => (float) $income,
                'total_expense' => (float) $expense,
                'created_at' => $balance->created_at,
                'updated_at' => $balance->updated_at,
            ];
        });

        return response()->json($result);
    }

    /**
     * Get a specific payment method balance.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $balance = PaymentMethodBalance::where('company_id', $companyId)
            ->findOrFail($id);

        // Calculate current balance
        $transactions = Transaction::where('company_id', $companyId)
            ->where('payment_method', $balance->payment_method)
            ->where('status', '!=', 'rejected')
            ->get();

        $income = $transactions
            ->where('type', 'income')
            ->sum('amount');

        $expense = $transactions
            ->where('type', 'expense')
            ->sum('amount');

        $currentBalance = $balance->opening_balance + $income - $expense;

        return response()->json([
            'id' => $balance->id,
            'company_id' => $balance->company_id,
            'payment_method' => $balance->payment_method,
            'opening_balance' => (float) $balance->opening_balance,
            'current_balance' => (float) $currentBalance,
            'total_income' => (float) $income,
            'total_expense' => (float) $expense,
            'created_at' => $balance->created_at,
            'updated_at' => $balance->updated_at,
        ]);
    }

    /**
     * Set or update opening balance for a payment method.
     */
    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'payment_method' => 'required|string|max:100',
            'opening_balance' => 'required|numeric|min:0',
        ]);

        // Check if payment method balance already exists
        $balance = PaymentMethodBalance::where('company_id', $companyId)
            ->where('payment_method', $validated['payment_method'])
            ->first();

        if ($balance) {
            $balance->update($validated);
        } else {
            $validated['company_id'] = $companyId;
            $balance = PaymentMethodBalance::create($validated);
        }

        // Calculate current balance
        $transactions = Transaction::where('company_id', $companyId)
            ->where('payment_method', $balance->payment_method)
            ->where('status', '!=', 'rejected')
            ->get();

        $income = $transactions
            ->where('type', 'income')
            ->sum('amount');

        $expense = $transactions
            ->where('type', 'expense')
            ->sum('amount');

        $currentBalance = $balance->opening_balance + $income - $expense;

        return response()->json([
            'id' => $balance->id,
            'company_id' => $balance->company_id,
            'payment_method' => $balance->payment_method,
            'opening_balance' => (float) $balance->opening_balance,
            'current_balance' => (float) $currentBalance,
            'total_income' => (float) $income,
            'total_expense' => (float) $expense,
            'created_at' => $balance->created_at,
            'updated_at' => $balance->updated_at,
        ], $balance->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Update opening balance for a payment method.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $balance = PaymentMethodBalance::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'opening_balance' => 'sometimes|required|numeric|min:0',
            'payment_method' => 'sometimes|required|string|max:100',
        ]);

        $balance->update($validated);

        // Calculate current balance
        $transactions = Transaction::where('company_id', $companyId)
            ->where('payment_method', $balance->payment_method)
            ->where('status', '!=', 'rejected')
            ->get();

        $income = $transactions
            ->where('type', 'income')
            ->sum('amount');

        $expense = $transactions
            ->where('type', 'expense')
            ->sum('amount');

        $currentBalance = $balance->opening_balance + $income - $expense;

        return response()->json([
            'id' => $balance->id,
            'company_id' => $balance->company_id,
            'payment_method' => $balance->payment_method,
            'opening_balance' => (float) $balance->opening_balance,
            'current_balance' => (float) $currentBalance,
            'total_income' => (float) $income,
            'total_expense' => (float) $expense,
            'created_at' => $balance->created_at,
            'updated_at' => $balance->updated_at,
        ]);
    }

    /**
     * Delete a payment method balance.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $balance = PaymentMethodBalance::where('company_id', $companyId)
            ->findOrFail($id);

        $balance->delete();

        return response()->json(['message' => 'Payment method balance deleted successfully']);
    }
}
