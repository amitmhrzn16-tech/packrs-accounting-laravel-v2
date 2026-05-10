<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CreditorEntry;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CreditorController extends Controller
{
    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'status' => 'nullable|in:outstanding,collected,cancelled',
            'vendor_id' => 'nullable|string|exists:vendors,id',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = CreditorEntry::with(['vendor:id,name', 'creator:id,name'])
            ->where('company_id', $companyId);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['vendor_id'])) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if (! empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        $rows = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json($rows);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'vendor_id' => 'required|string|exists:vendors,id',
            'date' => 'required|date_format:Y-m-d',
            'total_cod_amount' => 'nullable|numeric|min:0',
            'inside_valley_charges' => 'nullable|numeric|min:0',
            'outside_valley_charges' => 'nullable|numeric|min:0',
            'out_of_country_charges' => 'nullable|numeric|min:0',
            'cancellation_charges' => 'nullable|numeric|min:0',
            'additional_charges' => 'nullable|numeric|min:0',
            'additional_charges_label' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;
        $validated['status'] = 'outstanding';

        $entry = CreditorEntry::create($validated);
        $entry->load(['vendor:id,name', 'creator:id,name']);

        return response()->json($entry, 201);
    }

    public function show(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = CreditorEntry::with(['vendor:id,name', 'creator:id,name'])
            ->where('company_id', $companyId)
            ->findOrFail($id);

        return response()->json($entry);
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = CreditorEntry::where('company_id', $companyId)->findOrFail($id);
        if ($entry->status === 'collected') {
            return response()->json(['message' => 'Cannot edit a collected entry. Reverse the collection first.'], 422);
        }

        $validated = $request->validate([
            'vendor_id' => 'sometimes|required|string|exists:vendors,id',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'total_cod_amount' => 'sometimes|nullable|numeric|min:0',
            'inside_valley_charges' => 'sometimes|nullable|numeric|min:0',
            'outside_valley_charges' => 'sometimes|nullable|numeric|min:0',
            'out_of_country_charges' => 'sometimes|nullable|numeric|min:0',
            'cancellation_charges' => 'sometimes|nullable|numeric|min:0',
            'additional_charges' => 'sometimes|nullable|numeric|min:0',
            'additional_charges_label' => 'sometimes|nullable|string|max:255',
            'description' => 'sometimes|nullable|string|max:2000',
        ]);

        $entry->update($validated);
        $entry->load(['vendor:id,name', 'creator:id,name']);

        return response()->json($entry);
    }

    /**
     * Mark the entry collected. Captures the collection-side details
     * (date, payment method, amount, note) and posts an income
     * Transaction so the company P&L picks up the receivable as
     * income on collection. The transaction is sourced from
     * 'creditor_entry' so it can be cascade-deleted if the entry
     * itself is deleted.
     */
    public function collect(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = CreditorEntry::where('company_id', $companyId)->findOrFail($id);
        if ($entry->status === 'collected') {
            return response()->json(['message' => 'Already collected.'], 422);
        }
        if ($entry->status === 'cancelled') {
            return response()->json(['message' => 'Cannot collect a cancelled entry.'], 422);
        }

        $validated = $request->validate([
            'collected_date' => 'required|date_format:Y-m-d',
            'collected_amount' => 'required|numeric|min:0.01',
            'collected_payment_method' => 'required|string|max:100',
            'collected_description' => 'nullable|string|max:2000',
        ]);

        DB::transaction(function () use ($entry, $companyId, $validated, $request) {
            $entry->update(array_merge($validated, ['status' => 'collected']));

            Transaction::create([
                'company_id' => $companyId,
                'type' => 'income',
                'amount' => (float) $validated['collected_amount'],
                'particulars' => 'Vendor charges collected — ' . ($entry->vendor->name ?? 'vendor'),
                'date' => $validated['collected_date'],
                'payment_method' => $validated['collected_payment_method'],
                'source' => 'creditor_entry',
                'source_id' => $entry->id,
                'created_by_id' => $request->user()->id,
                'status' => 'approved',
            ]);
        });

        return response()->json($entry->fresh(['vendor:id,name', 'creator:id,name']));
    }

    public function cancel(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = CreditorEntry::where('company_id', $companyId)->findOrFail($id);
        if ($entry->status === 'collected') {
            return response()->json(['message' => 'Cannot cancel a collected entry.'], 422);
        }

        $entry->update(['status' => 'cancelled']);
        return response()->json($entry->fresh(['vendor:id,name', 'creator:id,name']));
    }

    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = CreditorEntry::where('company_id', $companyId)->findOrFail($id);
        $reason = $request->input('reason');

        DB::transaction(function () use ($entry, $companyId, $reason) {
            // Cascade-delete the linked income transaction (if any) so
            // P&L doesn't keep counting collection income from a row
            // that's been removed.
            $linked = Transaction::where('company_id', $companyId)
                ->where('source', 'creditor_entry')
                ->where('source_id', $entry->id)
                ->get();
            foreach ($linked as $txn) {
                $txn->deletionReason = $reason;
                $txn->delete();
            }

            $entry->deletionReason = $reason;
            $entry->delete();
        });

        return response()->json(['message' => 'Creditor entry deleted']);
    }

    /**
     * Auto-derived view: per-vendor outstanding charges based on
     * cod_cashouts that are still pending. Surfaces in the same
     * Creditors page so admins see what's still owed even if it
     * hasn't been raised manually.
     */
    public function fromCashouts(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $rows = DB::table('cod_cashouts')
            ->where('company_id', $companyId)
            ->where('status', 'pending')
            ->select(
                'id',
                'vendor_name',
                'date',
                'collection_amount',
                'cashout_amount',
                'commission',
                'inside_valley_charges',
                'outside_valley_charges',
                'banking_charges',
                'cancellation_charges',
                'additional_charges',
                'reference_no',
                'description',
            )
            ->orderBy('date', 'desc')
            ->get()
            ->map(function ($r) {
                $charges = (float) ($r->commission ?? 0)
                    + (float) ($r->inside_valley_charges ?? 0)
                    + (float) ($r->outside_valley_charges ?? 0)
                    + (float) ($r->banking_charges ?? 0)
                    + (float) ($r->cancellation_charges ?? 0)
                    + (float) ($r->additional_charges ?? 0);
                return [
                    'cashout_id' => $r->id,
                    'vendor_name' => $r->vendor_name,
                    'date' => $r->date,
                    'collection_amount' => (float) $r->collection_amount,
                    'cashout_amount' => (float) $r->cashout_amount,
                    'inside_valley_charges' => (float) ($r->inside_valley_charges ?? 0),
                    'outside_valley_charges' => (float) ($r->outside_valley_charges ?? 0),
                    'additional_charges' => (float) ($r->additional_charges ?? 0),
                    'total_charges' => round($charges, 2),
                    'reference_no' => $r->reference_no,
                    'description' => $r->description,
                ];
            });

        return response()->json(['data' => $rows]);
    }
}
