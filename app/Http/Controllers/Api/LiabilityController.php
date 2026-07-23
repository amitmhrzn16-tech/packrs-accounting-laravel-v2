<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LiabilityEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Loans borrowed and general payables — liabilities the company owes, tracked
 * manually. Outstanding entries are surfaced on the Payables page. This is a
 * tracking register and does not post to the GL.
 */
class LiabilityController extends Controller
{
    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'type' => 'nullable|in:loan_borrowed,payable',
            'status' => 'nullable|in:outstanding,paid,cancelled',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = LiabilityEntry::where('company_id', $companyId)->with('createdByUser:id,name');

        if (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        return response()->json(
            $query->orderBy('date', 'desc')->paginate($validated['per_page'] ?? 20)
        );
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'type' => 'required|in:loan_borrowed,payable',
            'counterparty' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date_format:Y-m-d',
            'due_date' => 'nullable|date_format:Y-m-d',
            'interest_rate' => 'nullable|numeric|min:0',
            'description' => 'nullable|string|max:1000',
        ]);

        $data['company_id'] = $companyId;
        $data['created_by'] = $request->user()->id;
        $data['status'] = 'outstanding';

        $entry = LiabilityEntry::create($data);

        return response()->json($entry->load('createdByUser:id,name'), 201);
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = LiabilityEntry::where('company_id', $companyId)->findOrFail($id);

        if ($entry->status === 'paid') {
            return response()->json(['message' => 'Cannot edit a settled entry.'], 422);
        }

        $data = $request->validate([
            'type' => 'sometimes|required|in:loan_borrowed,payable',
            'counterparty' => 'sometimes|required|string|max:255',
            'amount' => 'sometimes|required|numeric|min:0.01',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'due_date' => 'sometimes|nullable|date_format:Y-m-d',
            'interest_rate' => 'sometimes|nullable|numeric|min:0',
            'description' => 'sometimes|nullable|string|max:1000',
            'status' => 'sometimes|required|in:outstanding,cancelled',
        ]);

        $entry->update($data);

        return response()->json($entry->fresh('createdByUser:id,name'));
    }

    /**
     * Mark a liability settled (repaid). Records the payment side for the record;
     * cash movements are recorded separately in the ledger.
     */
    public function repay(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = LiabilityEntry::where('company_id', $companyId)->findOrFail($id);

        if ($entry->status !== 'outstanding') {
            return response()->json(['message' => 'Only outstanding entries can be settled.'], 422);
        }

        $data = $request->validate([
            'paid_amount' => 'required|numeric|min:0.01',
            'paid_date' => 'required|date_format:Y-m-d',
            'paid_payment_method' => 'nullable|string|max:100',
        ]);

        $entry->update([
            'status' => 'paid',
            'paid_amount' => $data['paid_amount'],
            'paid_date' => $data['paid_date'],
            'paid_payment_method' => $data['paid_payment_method'] ?? null,
        ]);

        return response()->json($entry->fresh('createdByUser:id,name'));
    }

    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = LiabilityEntry::where('company_id', $companyId)->findOrFail($id);
        $entry->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
