<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodCashout;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CodCashoutController extends Controller
{
    /**
     * Per-method COD flow snapshot — collected via riders vs. paid out
     * to vendors vs. still pending. Surfaces the gap between what's
     * sitting in the company's pots as undeposited COD receivable and
     * what's been cleared, broken down by the method the customer paid
     * into. Powers the dashboard COD widget.
     *
     * Optional `start_date` / `end_date` (Y-m-d) trim by cashout date
     * AND collection date.
     */
    public function flow(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);

        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        // Collected — only approved rider collections, since pending /
        // rejected daily_cash entries haven't actually moved cash into a
        // method bucket yet.
        $collectedRows = DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->where('category', 'rider_collection')
            ->where('status', 'approved')
            ->when($start, fn ($q) => $q->whereDate('date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('date', '<=', $end))
            ->select('payment_method', DB::raw('SUM(amount) as total'))
            ->groupBy('payment_method')
            ->get();

        // Top-level method on each row only covers single-method submissions.
        // Mixed submissions store the per-method split in the `lines` JSON.
        $linesRows = DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->where('category', 'rider_collection')
            ->where('status', 'approved')
            ->whereNotNull('lines')
            ->when($start, fn ($q) => $q->whereDate('date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('date', '<=', $end))
            ->select('lines', 'payment_method', 'amount')
            ->get();

        $collectedByMethod = [];
        foreach ($collectedRows as $r) {
            $collectedByMethod[$r->payment_method] = (float) $r->total;
        }
        // For mixed rows the top-level payment_method = 'mixed', amount = total.
        // Subtract that catch-all and re-add per the per-method `lines` split.
        foreach ($linesRows as $r) {
            if ($r->payment_method !== 'mixed') continue;
            $collectedByMethod['mixed'] = ($collectedByMethod['mixed'] ?? 0) - (float) $r->amount;
            $lines = is_string($r->lines) ? (json_decode($r->lines, true) ?: []) : [];
            foreach ($lines as $l) {
                $key = (string) ($l['payment_method'] ?? '');
                $amt = (float) ($l['amount'] ?? 0);
                if ($key === '' || $amt <= 0) continue;
                $collectedByMethod[$key] = ($collectedByMethod[$key] ?? 0) + $amt;
            }
        }
        unset($collectedByMethod['mixed']);

        $cashoutRows = DB::table('cod_cashouts')
            ->where('company_id', $companyId)
            ->whereIn('status', ['pending', 'completed'])
            ->when($start, fn ($q) => $q->whereDate('date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('date', '<=', $end))
            ->select('payment_method', 'status', DB::raw('SUM(cashout_amount) as total'))
            ->groupBy('payment_method', 'status')
            ->get();

        $paidByMethod = [];
        $pendingByMethod = [];
        foreach ($cashoutRows as $r) {
            $key = (string) ($r->payment_method ?? '');
            if ($key === '') continue;
            if ($r->status === 'completed') {
                $paidByMethod[$key] = (float) $r->total;
            } else {
                $pendingByMethod[$key] = (float) $r->total;
            }
        }

        $methods = PaymentMethod::where('company_id', $companyId)->get(['key', 'label']);
        $labelByKey = [];
        foreach ($methods as $m) {
            $labelByKey[$m->key] = $m->label;
        }

        $allKeys = array_unique(array_merge(
            array_keys($collectedByMethod),
            array_keys($paidByMethod),
            array_keys($pendingByMethod),
        ));

        $rows = [];
        foreach ($allKeys as $key) {
            $collected = $collectedByMethod[$key] ?? 0;
            $paid = $paidByMethod[$key] ?? 0;
            $pending = $pendingByMethod[$key] ?? 0;
            $rows[] = [
                'payment_method' => $key,
                'label' => $labelByKey[$key] ?? ucfirst(str_replace('_', ' ', $key)),
                'collected' => round($collected, 2),
                'cashed_out' => round($paid, 2),
                'pending_out' => round($pending, 2),
                'gap' => round($collected - $paid - $pending, 2),
            ];
        }

        usort($rows, fn ($a, $b) => abs($b['gap']) <=> abs($a['gap']));

        return response()->json(['data' => $rows]);
    }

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
                // payment_method intentionally left null — charges are
                // already physically in the cash bucket (collected from
                // customer, retained when paying vendor the lower
                // cashout_amount). This row is purely for P&L reporting;
                // it must NOT double-count toward any method's balance.
                // source_id links back to the cashout so destroy() can
                // cascade-delete the income row in lockstep.
                Transaction::create([
                    'company_id' => $companyId,
                    'type' => 'income',
                    'amount' => $charges,
                    'particulars' => 'COD service charges — ' . ($validated['vendor_name'] ?? ''),
                    'date' => $validated['date'],
                    'payment_method' => null,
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
