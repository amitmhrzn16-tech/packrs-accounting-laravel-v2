<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashReconciliation;
use App\Models\Company;
use Illuminate\Http\Request;

class CashReconciliationController extends Controller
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

        $query = CashReconciliation::where('company_id', $companyId);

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
            'physical_count' => 'required|numeric|min:0',
            'book_balance' => 'required|numeric',
            'notes' => 'nullable|string|max:1000',
        ]);

        $validated['difference'] = $validated['physical_count'] - $validated['book_balance'];
        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;

        return response()->json(CashReconciliation::create($validated), 201);
    }

    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $recon = CashReconciliation::where('company_id', $companyId)->findOrFail($id);

        $validated = $request->validate([
            'date' => 'sometimes|date_format:Y-m-d',
            'physical_count' => 'sometimes|numeric|min:0',
            'book_balance' => 'sometimes|numeric',
            'notes' => 'nullable|string|max:1000',
        ]);

        $physical = $validated['physical_count'] ?? $recon->physical_count;
        $book = $validated['book_balance'] ?? $recon->book_balance;
        $validated['difference'] = $physical - $book;

        $recon->update($validated);

        return response()->json($recon);
    }

    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $recon = CashReconciliation::where('company_id', $companyId)->findOrFail($id);
        $recon->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
