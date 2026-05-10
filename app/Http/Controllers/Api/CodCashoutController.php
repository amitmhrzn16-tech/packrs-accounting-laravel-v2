<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodCashout;
use App\Models\Transaction;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CodCashoutController extends Controller
{
    /**
     * List COD cashouts with filters.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'status' => 'nullable|in:pending,completed,rejected',
            'vendor_name' => 'nullable|string|max:255',
            'payment_method' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = CodCashout::where('company_id', $companyId)
            ->with('createdByUser');

        if (!empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }

        if (!empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['vendor_name'])) {
            $query->where('vendor_name', 'like', "%{$validated['vendor_name']}%");
        }

        if (!empty($validated['payment_method'])) {
            $query->where('payment_method', $validated['payment_method']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $cashouts = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json($cashouts);
    }

    /**
     * Create a new COD cashout entry.
     */
    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'vendor_name' => 'required|string|max:255',
            'date' => 'required|date_format:Y-m-d',
            'collection_amount' => 'required|numeric|min:0',
            'cashout_amount' => 'required|numeric|min:0',
            'commission' => 'nullable|numeric|min:0',
            'total_cod_payment' => 'nullable|numeric|min:0',
            'inside_valley_charges' => 'nullable|numeric|min:0',
            'outside_valley_charges' => 'nullable|numeric|min:0',
            'banking_charges' => 'nullable|numeric|min:0',
            'cancellation_charges' => 'nullable|numeric|min:0',
            'additional_charges' => 'nullable|numeric|min:0',
            'additional_charges_label' => 'nullable|string|max:255',
            'payment_method' => 'nullable|string|max:100',
            'reference_no' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:1000',
            'status' => 'sometimes|in:pending,completed,rejected',
            'attachment_url' => 'nullable|url',
        ]);

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;
        $validated['status'] = $validated['status'] ?? 'pending';

        // Block the entry if the chosen payment method doesn't have enough
        // available balance. Existing data without a registered payment
        // method skips the check (returns null).
        if (! empty($validated['payment_method'])) {
            app(PaymentBalanceService::class)->assertSufficient(
                $companyId,
                $validated['payment_method'],
                (float) $validated['cashout_amount'],
            );
        }

        $codCashout = DB::transaction(function () use ($validated, $companyId, $request) {
            $cashout = CodCashout::create($validated);

            // The cashout itself is a settlement — paying back cash that
            // was collected from customers on the vendor's behalf — so it
            // is NOT an expense. The company's actual revenue is the sum
            // of charges deducted from the collection. Record those as a
            // single income Transaction so they appear in P&L / reports.
            $charges = (float) ($validated['commission'] ?? 0)
                + (float) ($validated['inside_valley_charges'] ?? 0)
                + (float) ($validated['outside_valley_charges'] ?? 0)
                + (float) ($validated['banking_charges'] ?? 0)
                + (float) ($validated['cancellation_charges'] ?? 0)
                + (float) ($validated['additional_charges'] ?? 0);

            if ($charges > 0) {
                // payment_method copies the cashout's method so P&L /
                // reports can group income by the bucket the customer paid
                // into. The charges money is already physically in that
                // bucket (it stayed there when we paid the vendor the
                // lower cashout_amount) — so PaymentBalanceService skips
                // any transaction with source = 'cod_cashout' to avoid
                // double-counting it into the method's running balance.
                // source_id links back to the cashout so destroy() can
                // cascade-delete the income row in lockstep.
                Transaction::create([
                    'company_id' => $companyId,
                    'type' => 'income',
                    'amount' => $charges,
                    'particulars' => 'COD service charges — ' . ($validated['vendor_name'] ?? ''),
                    'date' => $validated['date'],
                    'payment_method' => $validated['payment_method'] ?? null,
                    'reference_no' => $validated['reference_no'] ?? null,
                    'source' => 'cod_cashout',
                    'source_id' => $cashout->id,
                    'created_by_id' => $request->user()->id,
                    'status' => 'approved',
                ]);
            }

            return $cashout;
        });
        $codCashout->load('createdByUser');

        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_COD_CASHOUT, 'COD cashout created', [
            'Vendor' => $codCashout->vendor_name,
            'Cashout amount' => number_format((float) $codCashout->cashout_amount, 2),
            'Commission' => number_format((float) ($codCashout->commission ?? 0), 2),
            'Date' => $codCashout->date,
            'Payment method' => $codCashout->payment_method,
            'Created by' => $request->user()->name ?? $request->user()->email,
        ]);

        return response()->json($codCashout, 201);
    }

    /**
     * Get a specific COD cashout entry.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $codCashout = CodCashout::where('company_id', $companyId)
            ->with('createdByUser')
            ->findOrFail($id);

        return response()->json($codCashout);
    }

    /**
     * Update a COD cashout entry.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $codCashout = CodCashout::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'vendor_name' => 'sometimes|required|string|max:255',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'collection_amount' => 'sometimes|required|numeric|min:0',
            'cashout_amount' => 'sometimes|required|numeric|min:0',
            'commission' => 'sometimes|nullable|numeric|min:0',
            'total_cod_payment' => 'sometimes|nullable|numeric|min:0',
            'inside_valley_charges' => 'sometimes|nullable|numeric|min:0',
            'outside_valley_charges' => 'sometimes|nullable|numeric|min:0',
            'banking_charges' => 'sometimes|nullable|numeric|min:0',
            'cancellation_charges' => 'sometimes|nullable|numeric|min:0',
            'additional_charges' => 'sometimes|nullable|numeric|min:0',
            'additional_charges_label' => 'sometimes|nullable|string|max:255',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'reference_no' => 'sometimes|nullable|string|max:100',
            'description' => 'sometimes|nullable|string|max:1000',
            'status' => 'sometimes|required|in:pending,completed,rejected',
            'attachment_url' => 'sometimes|nullable|url',
        ]);

        $codCashout->update($validated);
        $codCashout->load('createdByUser');

        return response()->json($codCashout);
    }

    public function approve(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (!$request->user()->canApprove()) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }
        $entry = CodCashout::where('company_id', $companyId)->findOrFail($id);
        $entry->updateQuietly([
            'status' => 'completed',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $entry->writeEntryLog('approved');
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_COD_CASHOUT, 'COD cashout approved', [
            'Vendor' => $entry->vendor_name,
            'Cashout amount' => number_format((float) $entry->cashout_amount, 2),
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
        $entry = CodCashout::where('company_id', $companyId)->findOrFail($id);
        $entry->updateQuietly(['status' => 'cancelled']);
        $entry->writeEntryLog('rejected', [], $request->input('reason'));
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_COD_CASHOUT, 'COD cashout rejected', [
            'Vendor' => $entry->vendor_name,
            'Cashout amount' => number_format((float) $entry->cashout_amount, 2),
            'Rejected by' => $request->user()->name ?? $request->user()->email,
        ], '#ef4444');
        return response()->json($entry->fresh());
    }

    /**
     * Delete a COD cashout entry.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $codCashout = CodCashout::where('company_id', $companyId)
            ->findOrFail($id);

        $reason = $request->input('reason');

        DB::transaction(function () use ($codCashout, $companyId, $reason) {
            // Cascade-delete the sibling income transaction this cashout
            // created (the service-charges row in P&L). Without this the
            // income stays on the books even though its source is gone.
            // Reason propagates so the audit log shows why both rows were
            // removed in the same admin action.
            $linked = \App\Models\Transaction::where('company_id', $companyId)
                ->where('source', 'cod_cashout')
                ->where('source_id', $codCashout->id)
                ->get();
            foreach ($linked as $txn) {
                $txn->deletionReason = $reason;
                $txn->delete();
            }

            $codCashout->deletionReason = $reason;
            $codCashout->delete();
        });

        return response()->json(['message' => 'COD cashout entry deleted successfully']);
    }
}
