<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Transaction;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;

class IntercompanyController extends Controller
{
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($companyId);

        $transactions = Transaction::where('company_id', $companyId)
            ->where('source', 'intercompany')
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->with('company', 'category')
            ->paginate(50);

        return response()->json($transactions);
    }

    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($companyId);

        $validated = $request->validate([
            'to_company_id' => 'required|string|exists:companies,id',
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date_format:Y-m-d',
            'transfer_type' => 'required|in:loan,repayment',
            'payment_method' => 'nullable|string|max:100',
            'reference_no' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:2000',
        ]);

        $to = Company::findOrFail($validated['to_company_id']);
        $isLoan = $validated['transfer_type'] === 'loan';

        if ($isLoan) {
            app(\App\Services\PaymentBalanceService::class)
                ->assertSufficient($companyId, $validated['payment_method'] ?? 'bank', (float) $validated['amount']);
        }

        $txn = Transaction::create([
            'company_id' => $companyId,
            'type' => $isLoan ? 'expense' : 'income',
            'amount' => $validated['amount'],
            'date' => $validated['date'],
            'payment_method' => $validated['payment_method'] ?? 'bank',
            'reference_no' => $validated['reference_no'] ?? null,
            'particulars' => sprintf(
                '%s %s %s: %s',
                $isLoan ? 'Loan to' : 'Repayment from',
                $to->name,
                $validated['transfer_type'],
                $validated['description'] ?? ''
            ),
            'source' => 'intercompany',
            'status' => 'pending',
            'created_by_id' => $request->user()->id,
        ]);

        $txn->load('company', 'category');

        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_INTERCOMPANY, 'Intercompany ' . $validated['transfer_type'], [
            'From' => optional($txn->company)->name ?? $companyId,
            'To' => $to->name,
            'Amount' => number_format((float) $txn->amount, 2),
            'Date' => $txn->date,
            'Payment method' => $txn->payment_method,
            'Created by' => $request->user()->name ?? $request->user()->email,
        ]);

        return response()->json($txn, 201);
    }

    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $txn = Transaction::where('company_id', $companyId)
            ->where('source', 'intercompany')
            ->findOrFail($id);

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0.01',
            'date' => 'sometimes|date_format:Y-m-d',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'reference_no' => 'sometimes|nullable|string|max:100',
            'particulars' => 'sometimes|nullable|string|max:2000',
            'status' => 'sometimes|in:pending,approved,rejected',
        ]);

        $txn->update($validated);
        $txn->load('company', 'category');

        return response()->json($txn);
    }

    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Transaction::where('company_id', $companyId)
            ->where('source', 'intercompany')
            ->findOrFail($id)
            ->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
