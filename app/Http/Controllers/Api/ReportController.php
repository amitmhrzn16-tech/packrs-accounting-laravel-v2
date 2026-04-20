<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Generate comprehensive financial report with breakdowns.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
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
