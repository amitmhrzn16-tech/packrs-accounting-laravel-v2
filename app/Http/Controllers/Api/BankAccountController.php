<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use Illuminate\Http\Request;

class BankAccountController extends Controller
{
    /**
     * List bank accounts for a company.
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $bankAccounts = BankAccount::where('company_id', $companyId)
            ->with('bankTransactions', 'bankReconciliations')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($bankAccounts);
    }

    /**
     * Create a new bank account.
     */
    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'account_name' => 'required|string|max:255',
            'bank_name' => 'required|string|max:255',
            'account_number' => 'required|string|max:50|unique:bank_accounts,account_number',
            'branch' => 'nullable|string|max:255',
            'account_type' => 'required|string|max:50',
            'opening_balance' => 'required|numeric|min:0',
        ]);

        $validated['company_id'] = $companyId;

        $bankAccount = BankAccount::create($validated);
        $bankAccount->load('bankTransactions', 'bankReconciliations');

        return response()->json($bankAccount, 201);
    }

    /**
     * Get a specific bank account.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $bankAccount = BankAccount::where('company_id', $companyId)
            ->with('bankTransactions', 'bankReconciliations')
            ->findOrFail($id);

        return response()->json($bankAccount);
    }

    /**
     * Update a bank account.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $bankAccount = BankAccount::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'account_name' => 'sometimes|required|string|max:255',
            'bank_name' => 'sometimes|required|string|max:255',
            'account_number' => 'sometimes|required|string|max:50|unique:bank_accounts,account_number,'.$id,
            'branch' => 'sometimes|nullable|string|max:255',
            'account_type' => 'sometimes|required|string|max:50',
            'opening_balance' => 'sometimes|required|numeric|min:0',
        ]);

        $bankAccount->update($validated);
        $bankAccount->load('bankTransactions', 'bankReconciliations');

        return response()->json($bankAccount);
    }

    /**
     * Delete a bank account.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $bankAccount = BankAccount::where('company_id', $companyId)
            ->findOrFail($id);

        $bankAccount->delete();

        return response()->json(['message' => 'Bank account deleted successfully']);
    }
}
