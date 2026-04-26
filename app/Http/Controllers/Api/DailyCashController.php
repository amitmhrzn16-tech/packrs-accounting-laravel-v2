<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyCashPayment as DailyCash;
// approve action defined below

use App\Models\Transaction;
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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'staff_id' => 'nullable|string',
            'status' => 'nullable|in:pending,approved,rejected',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = DailyCash::where('company_id', $companyId)
            ->with('staff', 'createdByUser');

        if (!empty($validated['date'])) {
            $query->whereDate('date', $validated['date']);
        }

        if (!empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (!empty($validated['status'])) {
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
        if (!$request->user()->hasCompanyAccess($companyId)) {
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

        if (!empty($validated['lines'])) {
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

                // Create one Transaction per payment-method leg so each leg
                // syncs into Cash Reconciliation and per-method balances.
                if ($validated['status'] === 'approved') {
                    $legs = !empty($validated['lines'])
                        ? $validated['lines']
                        : [[
                            'payment_method' => $validated['payment_method'] ?? null,
                            'description' => $validated['description'] ?? null,
                            'amount' => $validated['amount'],
                        ]];

                    $primaryTxId = null;
                    foreach ($legs as $leg) {
                        $tx = Transaction::create([
                            'company_id' => $companyId,
                            'type' => 'income',
                            'amount' => (float) $leg['amount'],
                            'category_id' => $validated['category_id'] ?? null,
                            'particulars' => $leg['description']
                                ?? $validated['description']
                                ?? 'Daily cash entry',
                            'date' => $validated['date'],
                            'payment_method' => $leg['payment_method'] ?? $validated['payment_method'] ?? null,
                            'reference_no' => $validated['reference_no'] ?? null,
                            'source' => 'daily_cash',
                            'created_by_id' => $request->user()->id,
                            'status' => 'completed',
                        ]);
                        if ($primaryTxId === null) $primaryTxId = $tx->id;
                    }

                    if ($primaryTxId !== null) {
                        $dailyCash->transaction_id = $primaryTxId;
                        $dailyCash->save();
                    }
                }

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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $dailyCash = DailyCash::where('company_id', $companyId)
            ->with('staff', 'createdByUser')
            ->findOrFail($id);

        return response()->json($dailyCash);
    }

    public function approve(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (!$request->user()->canApprove()) {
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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (!$request->user()->canApprove()) {
            return response()->json(['message' => 'Only admins or accountants can reject entries'], 403);
        }
        $entry = DailyCash::where('company_id', $companyId)->findOrFail($id);
        $entry->updateQuietly([
            'status' => 'rejected',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $entry->writeEntryLog('rejected');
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
        if (!$request->user()->hasCompanyAccess($companyId)) {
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

        if (array_key_exists('lines', $validated) && is_array($validated['lines']) && !empty($validated['lines'])) {
            $validated['amount'] = array_sum(array_map(fn ($l) => (float) $l['amount'], $validated['lines']));
        }

        try {
            return DB::transaction(function () use ($request, $dailyCash, $validated) {
                $oldStatus = $dailyCash->status;
                $newStatus = $validated['status'] ?? $oldStatus;

                // Handle status transitions
                if ($oldStatus !== 'approved' && $newStatus === 'approved') {
                    // Create transaction when approving
                    $transaction = Transaction::create([
                        'company_id' => $dailyCash->company_id,
                        'type' => 'income',
                        'amount' => $validated['amount'] ?? $dailyCash->amount,
                        'category_id' => $validated['category_id'] ?? $dailyCash->category_id,
                        'particulars' => $validated['description'] ?? $dailyCash->description ?? 'Daily cash entry',
                        'date' => $validated['date'] ?? $dailyCash->date,
                        'payment_method' => $validated['payment_method'] ?? $dailyCash->payment_method,
                        'reference_no' => $validated['reference_no'] ?? $dailyCash->reference_no,
                        'source' => 'daily_cash',
                        'created_by_id' => $request->user()->id,
                        'status' => 'completed',
                    ]);

                    $validated['transaction_id'] = $transaction->id;
                } elseif ($oldStatus === 'approved' && $newStatus !== 'approved' && $dailyCash->transaction_id) {
                    // Delete transaction when unapproving
                    Transaction::find($dailyCash->transaction_id)?->delete();
                    $validated['transaction_id'] = null;
                }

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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $dailyCash = DailyCash::where('company_id', $companyId)
            ->findOrFail($id);

        try {
            DB::transaction(function () use ($dailyCash) {
                // Delete linked transaction if exists
                if ($dailyCash->transaction_id) {
                    Transaction::find($dailyCash->transaction_id)?->delete();
                }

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
