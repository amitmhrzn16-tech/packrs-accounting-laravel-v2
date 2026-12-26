<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyCashPayment as DailyCash;
use App\Models\Transaction;
// approve action defined below

use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DailyCashController extends Controller
{
    /**
     * List daily cash entries with filters.
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'staff_id' => 'nullable|string',
            'status' => 'nullable|in:pending,approved,rejected',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = DailyCash::where('company_id', $companyId)
            ->with('staff', 'createdByUser');

        if (! empty($validated['date'])) {
            $query->whereDateFrom('date', $validated['date'])
                ->whereDateUpTo('date', $validated['date']);
        }

        if (! empty($validated['start_date'])) {
            $query->whereDateFrom('date', $validated['start_date']);
        }

        if (! empty($validated['end_date'])) {
            $query->whereDateUpTo('date', $validated['end_date']);
        }

        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $entries = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json($entries);
    }

    /**
     * Create a new daily cash entry and linked transaction.
     */
    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'required|string|exists:staff,id',
            'date' => 'required|date_format:Y-m-d',
            'amount' => 'nullable|numeric|min:0',
            'description' => 'nullable|string|max:1000',
            'payment_method' => 'nullable|string|max:100',
            'category_id' => 'nullable|string|exists:categories,id',
            'category' => 'nullable|string|max:100',
            'reference_no' => 'nullable|string|max:100',
            'status' => 'required|in:pending,approved,rejected',
            'lines' => 'nullable|array',
            'lines.*.payment_method' => 'nullable|string|max:100',
            'lines.*.category' => 'nullable|string|max:100',
            'lines.*.description' => 'nullable|string|max:500',
            'lines.*.amount' => 'required_with:lines|numeric|min:0.01',
        ]);

        if (! empty($validated['lines'])) {
            $validated['amount'] = array_sum(array_map(fn ($l) => (float) $l['amount'], $validated['lines']));
        }
        if (empty($validated['amount']) || $validated['amount'] <= 0) {
            return response()->json(['message' => 'Either amount or at least one line is required'], 422);
        }

        try {
            return DB::transaction(function () use ($request, $companyId, $validated) {
                // Create daily cash entry
                $validated['company_id'] = $companyId;
                $validated['created_by'] = $request->user()->id;

                $dailyCash = DailyCash::create($validated);

                // Daily cash entries are COD collection (held cash to be
                // settled via COD cashout) — not income or expense. We do
                // not create a Transaction row here so they don't pollute
                // P&L. Cash Reconciliation, Transactions list, and Contra
                // pages query /daily-cash directly to surface them.

                $dailyCash->load('staff', 'createdByUser');

                app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_DAILY_CASH, 'Daily cash entry created', [
                    'Staff' => optional($dailyCash->staff)->name,
                    'Date' => $dailyCash->date?->toDateString() ?? $dailyCash->date,
                    'Total amount' => number_format((float) $dailyCash->amount, 2),
                    'Lines' => is_array($dailyCash->lines) ? count($dailyCash->lines) : 1,
                    'Status' => $dailyCash->status,
                    'Created by' => $request->user()->name ?? $request->user()->email,
                ]);

                return response()->json($dailyCash, 201);
            });
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to create daily cash entry',
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Get a specific daily cash entry.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $dailyCash = DailyCash::where('company_id', $companyId)
            ->with('staff', 'createdByUser')
            ->findOrFail($id);

        return response()->json($dailyCash);
    }

    public function approve(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }
        $entry = DailyCash::where('company_id', $companyId)->findOrFail($id);
        $entry->updateQuietly([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $entry->writeEntryLog('approved');
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_DAILY_CASH, 'Daily cash approved', [
            'Amount' => number_format((float) $entry->amount, 2),
            'Date' => $entry->date,
            'Approved by' => $request->user()->name ?? $request->user()->email,
        ], '#22c55e');

        return response()->json($entry->fresh());
    }

    public function reject(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can reject entries'], 403);
        }
        $entry = DailyCash::where('company_id', $companyId)->findOrFail($id);
        $entry->updateQuietly([
            'status' => 'rejected',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $entry->writeEntryLog('rejected', [], $request->input('reason'));
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_DAILY_CASH, 'Daily cash rejected', [
            'Amount' => number_format((float) $entry->amount, 2),
            'Date' => $entry->date,
            'Rejected by' => $request->user()->name ?? $request->user()->email,
        ], '#ef4444');

        return response()->json($entry->fresh());
    }

    /**
     * Update or change status of a daily cash entry.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $dailyCash = DailyCash::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'staff_id' => 'sometimes|required|string|exists:staff,id',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'amount' => 'sometimes|nullable|numeric|min:0',
            'description' => 'sometimes|nullable|string|max:1000',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'category_id' => 'sometimes|nullable|string|exists:categories,id',
            'category' => 'sometimes|nullable|string|max:100',
            'reference_no' => 'sometimes|nullable|string|max:100',
            'status' => 'sometimes|required|in:pending,approved,rejected',
            'lines' => 'sometimes|nullable|array',
            'lines.*.payment_method' => 'nullable|string|max:100',
            'lines.*.category' => 'nullable|string|max:100',
            'lines.*.description' => 'nullable|string|max:500',
            'lines.*.amount' => 'required_with:lines|numeric|min:0.01',
        ]);

        if (array_key_exists('lines', $validated) && is_array($validated['lines']) && ! empty($validated['lines'])) {
            $validated['amount'] = array_sum(array_map(fn ($l) => (float) $l['amount'], $validated['lines']));
        }

        try {
            return DB::transaction(function () use ($dailyCash, $validated) {
                // Daily cash entries are COD collection — held cash settled
                // separately via COD cashout. They no longer create or
                // touch Transaction rows; approval flips status only.
                $dailyCash->update($validated);
                $dailyCash->load('staff', 'createdByUser');

                return response()->json($dailyCash);
            });
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to update daily cash entry',
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Delete a daily cash entry.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $dailyCash = DailyCash::where('company_id', $companyId)
            ->findOrFail($id);

        try {
            $reason = $request->input('reason');
            DB::transaction(function () use ($dailyCash, $reason) {
                // Delete linked transaction if exists — propagate the reason
                // so the audit log shows why the side-effect row was removed.
                if ($dailyCash->transaction_id) {
                    $linked = Transaction::find($dailyCash->transaction_id);
                    if ($linked) {
                        $linked->deletionReason = $reason;
                        $linked->delete();
                    }
                }

                $dailyCash->deletionReason = $reason;
                $dailyCash->delete();
            });

            return response()->json(['message' => 'Daily cash entry deleted successfully']);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to delete daily cash entry',
                'error' => $e->getMessage(),
            ], 400);
        }
    }
}
