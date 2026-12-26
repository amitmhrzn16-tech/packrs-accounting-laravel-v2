<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\AdvanceRecovery;
use App\Models\Company;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdvancePaymentController extends Controller
{
    /**
     * How much a staff member may owe before an admin has to approve it.
     *
     * Outstanding, not lifetime: recovering an advance frees the headroom back
     * up, and a cancelled one stops counting. The figure is per company and
     * can be switched off entirely (Settings → Payroll & Cash), so it is read
     * from the company rather than hard-coded here; null means no limit, which
     * is not the same as a very large one. AdvancesPage.tsx draws its warning
     * banner from the same two fields, served by /companies/{id}.
     */
    private function capFor(string $companyId): ?float
    {
        $company = Company::find($companyId);

        return $company
            ? $company->advanceOutstandingCap()
            : Company::DEFAULT_ADVANCE_LIMIT;
    }

    /**
     * List advance payments with filters.
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'nullable|string',
            'status' => 'nullable|in:pending,partial,recovered,cancelled',
            'search' => 'nullable|string|max:255',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'include_inactive' => 'nullable|boolean',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = AdvancePayment::where('company_id', $companyId)
            ->with('staff', 'createdByUser', 'advanceRecoveries');

        if (empty($validated['include_inactive'])) {
            $query->whereHas('staff', function ($q) {
                $q->where('is_active', true);
            });
        }

        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->whereHas('staff', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        // What is still owed on advances given before the range: a debt does not
        // end with the year it was given in, so a page showing one year has to
        // be able to say so.
        $earlierDue = empty($validated['start_date']) ? null : round((float) (clone $query)
            ->whereDateBefore('date', $validated['start_date'])
            ->where('status', '!=', 'cancelled')
            ->whereColumn('amount', '>', DB::raw('COALESCE(recovered_amount, 0)'))
            ->sum(DB::raw('amount - COALESCE(recovered_amount, 0)')), 2);

        if (! empty($validated['start_date'])) {
            $query->whereDateFrom('date', $validated['start_date']);
        }

        if (! empty($validated['end_date'])) {
            $query->whereDateUpTo('date', $validated['end_date']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $advances = $query->orderBy('date', 'desc')
            ->paginate($perPage);

        return response()->json($earlierDue === null
            ? $advances
            : ['earlier_due' => $earlierDue] + $advances->toArray());
    }

    /**
     * Create a new advance payment.
     */
    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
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
            'override_approved' => 'sometimes|boolean',
        ]);

        $overrideRequested = (bool) ($validated['override_approved'] ?? false);
        unset($validated['override_approved']);

        $outstanding = (float) AdvancePayment::where('company_id', $companyId)
            ->where('staff_id', $validated['staff_id'])
            ->whereNotIn('status', ['recovered', 'cancelled'])
            ->selectRaw('COALESCE(SUM(amount - recovered_amount), 0) as total')
            ->value('total');
        $projected = $outstanding + (float) $validated['amount'];
        $cap = $this->capFor((string) $companyId);
        $overCap = $cap !== null && $projected > $cap;

        if ($overCap) {
            if (! $overrideRequested || ! $request->user()->canApproveAdvances($companyId)) {
                return response()->json([
                    'message' => sprintf(
                        'Outstanding advance for this staff would reach %s, which exceeds the %s limit. Admin approval is required.',
                        number_format($projected, 2),
                        number_format($cap, 2)
                    ),
                    'outstanding' => $outstanding,
                    'cap' => $cap,
                    'requires_override' => true,
                ], 422);
            }
        }

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;
        $validated['recovered_amount'] = 0;
        $validated['status'] = $validated['status'] ?? 'pending';

        if ($overCap && $overrideRequested) {
            $validated['approved_by'] = $request->user()->id;
            $validated['approved_at'] = now();
        }

        app(PaymentBalanceService::class)
            ->assertSufficient($companyId, $validated['payment_method'] ?? null, (float) $validated['amount']);

        $advance = AdvancePayment::create($validated);
        $advance->load('staff', 'createdByUser', 'advanceRecoveries');

        $totalOutstandingAfter = $outstanding + (float) $advance->amount;
        app(SlackNotifier::class)->notifyForCompanyId(
            $companyId,
            SlackNotifier::MODULE_ADVANCES,
            $overCap && $overrideRequested ? 'Advance (admin override approved)' : 'New advance — awaiting approval',
            [
                'Staff' => optional($advance->staff)->name ?? $advance->staff_id,
                'Amount' => number_format((float) $advance->amount, 2),
                'Date' => $advance->date?->toDateString() ?? $advance->date,
                'Outstanding after this' => number_format($totalOutstandingAfter, 2),
                'Cap' => $cap === null ? 'No limit' : number_format($cap, 2),
                'Created by' => $request->user()->name ?? $request->user()->email,
                'Reason' => $advance->reason,
            ]
        );

        return response()->json($advance, 201);
    }

    /**
     * Get a specific advance payment.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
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
        if (! $request->user()->hasCompanyAccess($companyId)) {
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
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApproveAdvances($companyId)) {
            return response()->json(['message' => 'Only company admins can approve advances'], 403);
        }
        $advance = AdvancePayment::where('company_id', $companyId)->with('staff')->findOrFail($id);
        $advance->updateQuietly([
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'status' => $advance->status === 'cancelled' ? 'pending' : $advance->status,
        ]);
        $advance->writeEntryLog('approved');
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_ADVANCES, 'Advance approved', [
            'Staff' => optional($advance->staff)->name,
            'Amount' => number_format((float) $advance->amount, 2),
            'Approved by' => $request->user()->name ?? $request->user()->email,
        ], '#22c55e');

        return response()->json($advance->fresh());
    }

    public function reject(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApproveAdvances($companyId)) {
            return response()->json(['message' => 'Only company admins can reject advances'], 403);
        }
        $advance = AdvancePayment::where('company_id', $companyId)->with('staff')->findOrFail($id);
        $advance->updateQuietly([
            'approved_by' => null,
            'approved_at' => null,
            'status' => 'cancelled',
        ]);
        $advance->writeEntryLog('rejected', [], $request->input('reason'));
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_ADVANCES, 'Advance rejected', [
            'Staff' => optional($advance->staff)->name,
            'Amount' => number_format((float) $advance->amount, 2),
            'Rejected by' => $request->user()->name ?? $request->user()->email,
        ], '#ef4444');

        return response()->json($advance->fresh());
    }

    /**
     * Update an advance payment.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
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
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $advance = AdvancePayment::where('company_id', $companyId)
            ->findOrFail($id);

        $advance->deletionReason = $request->input('reason');
        $advance->delete();

        return response()->json(['message' => 'Advance payment deleted successfully']);
    }
}
