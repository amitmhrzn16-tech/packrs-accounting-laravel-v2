<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\AdvanceRecovery;
use Illuminate\Http\Request;

class AdvancePaymentController extends Controller
{
    /**
     * List advance payments with filters.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'nullable|string',
            'status' => 'nullable|in:pending,partial,recovered,cancelled',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = AdvancePayment::where('company_id', $companyId)
            ->with('staff', 'createdByUser', 'advanceRecoveries');

        if (!empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->whereHas('staff', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        $perPage = $validated['per_page'] ?? 20;
        $advances = $query->orderBy('date', 'desc')
            ->paginate($perPage);

        return response()->json($advances);
    }

    /**
     * Create a new advance payment.
     */
    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'required|string|exists:staff,id',
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date_format:Y-m-d',
            'reason' => 'nullable|string|max:1000',
            'payment_method' => 'nullable|string|max:100',
            'status' => 'sometimes|in:pending,partial,recovered,cancelled',
            'recovery_deadline' => 'nullable|date_format:Y-m-d',
            'interest_rate' => 'nullable|numeric|min:0|max:100',
            'monthly_deduction' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
        ]);

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;
        $validated['recovered_amount'] = 0;
        $validated['status'] = $validated['status'] ?? 'pending';

        $advance = AdvancePayment::create($validated);
        $advance->load('staff', 'createdByUser', 'advanceRecoveries');

        return response()->json($advance, 201);
    }

    /**
     * Get a specific advance payment.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $advance = AdvancePayment::where('company_id', $companyId)
            ->with('staff', 'createdByUser', 'advanceRecoveries')
            ->findOrFail($id);

        return response()->json($advance);
    }

    /**
     * Record a recovery against an advance payment.
     */
    public function recover(Request $request, $companyId, $advanceId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $advance = AdvancePayment::where('company_id', $companyId)
            ->findOrFail($advanceId);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date_format:Y-m-d',
            'notes' => 'nullable|string|max:1000',
        ]);

        // Check if recovery amount exceeds remaining balance
        $remainingBalance = $advance->amount - $advance->recovered_amount;
        if ($validated['amount'] > $remainingBalance) {
            return response()->json([
                'message' => "Recovery amount cannot exceed remaining balance of {$remainingBalance}",
            ], 422);
        }

        // Create recovery record
        $recovery = AdvanceRecovery::create([
            'advance_id' => $advanceId,
            'amount' => $validated['amount'],
            'date' => $validated['date'],
            'notes' => $validated['notes'],
            'recovered_by' => $request->user()->id,
        ]);

        // Update recovered amount
        $newRecoveredAmount = $advance->recovered_amount + $validated['amount'];
        $advance->recovered_amount = $newRecoveredAmount;

        // Update status
        if ($newRecoveredAmount >= $advance->amount) {
            $advance->status = 'recovered';
        } elseif ($newRecoveredAmount > 0) {
            $advance->status = 'partial';
        }

        $advance->save();
        $advance->load('staff', 'createdByUser', 'advanceRecoveries');

        return response()->json([
            'message' => 'Recovery recorded successfully',
            'recovery' => $recovery,
            'advance' => $advance,
        ], 201);
    }

    public function approve(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (!$request->user()->canApprove()) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }
        $advance = AdvancePayment::where('company_id', $companyId)->findOrFail($id);
        $advance->update([
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        return response()->json($advance->fresh());
    }

    /**
     * Update an advance payment.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $advance = AdvancePayment::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'staff_id' => 'sometimes|required|string|exists:staff,id',
            'amount' => 'sometimes|required|numeric|min:0.01',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'reason' => 'sometimes|nullable|string|max:1000',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'status' => 'sometimes|required|in:pending,partial,recovered,cancelled',
            'recovery_deadline' => 'sometimes|nullable|date_format:Y-m-d',
            'interest_rate' => 'sometimes|nullable|numeric|min:0|max:100',
            'monthly_deduction' => 'sometimes|nullable|numeric|min:0',
            'notes' => 'sometimes|nullable|string|max:2000',
        ]);

        $advance->update($validated);
        $advance->load('staff', 'createdByUser', 'advanceRecoveries');

        return response()->json($advance);
    }

    /**
     * Delete an advance payment.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $advance = AdvancePayment::where('company_id', $companyId)
            ->findOrFail($id);

        $advance->delete();

        return response()->json(['message' => 'Advance payment deleted successfully']);
    }
}
