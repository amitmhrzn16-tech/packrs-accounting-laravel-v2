<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ContraEntry;
use Illuminate\Http\Request;

class ContraEntryController extends Controller
{
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = ContraEntry::where('company_id', $companyId)
            ->with('fromAccount', 'toAccount');

        if (! empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        $perPage = $validated['per_page'] ?? 20;

        return response()->json($query->orderBy('date', 'desc')->paginate($perPage));
    }

    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($companyId);

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'reference' => 'nullable|string|max:100',
            'from_account_id' => 'required|string|exists:bank_accounts,id',
            'to_account_id' => 'required|string|different:from_account_id|exists:bank_accounts,id',
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string|max:1000',
        ]);

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;

        $entry = ContraEntry::create($validated)->load('fromAccount', 'toAccount');

        return response()->json($entry, 201);
    }

    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = ContraEntry::where('company_id', $companyId)->findOrFail($id);

        $validated = $request->validate([
            'date' => 'sometimes|date_format:Y-m-d',
            'reference' => 'nullable|string|max:100',
            'from_account_id' => 'sometimes|string|exists:bank_accounts,id',
            'to_account_id' => 'sometimes|string|different:from_account_id|exists:bank_accounts,id',
            'amount' => 'sometimes|numeric|min:0.01',
            'notes' => 'nullable|string|max:1000',
        ]);

        $entry->update($validated);
        $entry->load('fromAccount', 'toAccount');

        return response()->json($entry);
    }

    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = ContraEntry::where('company_id', $companyId)->findOrFail($id);
        $entry->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
