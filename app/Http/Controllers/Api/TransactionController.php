<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TransactionController extends Controller
{
    /**
     * May this person approve — or reject — an entry of this type?
     *
     * The `approve` grant on the module the entry belongs to, which is the tick
     * in Settings → Permissions and the same question `batchApprove` has always
     * asked. Single approve/reject asked `canApprove()` instead, which reads the
     * member's role and accepts only `company_admin` or `accountant`. The two
     * disagreed in both directions: somebody on a role their company defined
     * held the grant and was refused, while approving in bulk went by the grant
     * and one at a time went by the role.
     *
     * The module is `expenses`, plural — `expense` is the transaction type, and
     * no grant is ever written under that name.
     *
     * `transactions` counts too: the Transactions page lists both kinds and its
     * buttons post here, so somebody granted Approve there means it.
     */
    private function mayApprove(Request $request, string $companyId, ?string $type): bool
    {
        $user = $request->user();

        foreach ([self::moduleForType($type), 'transactions'] as $module) {
            if ($user->hasFeatureAccess($companyId, $module, 'approve')) {
                return true;
            }
        }

        return false;
    }

    private static function moduleForType(?string $type): string
    {
        return $type === 'income' ? 'income' : 'expenses';
    }

    private static function noApprovePermission(?string $type): string
    {
        $label = $type === 'income' ? 'income' : 'expense';

        return "You do not have permission to approve or reject {$label} entries. "
            .'Ask an administrator to grant it in Settings → Permissions.';
    }

    /**
     * List transactions with filtering, searching, and pagination.
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'type' => 'nullable|in:income,expense',
            'category_id' => 'nullable|string',
            'payment_method' => 'nullable|string',
            'staff_id' => 'nullable|string',
            'vehicle_id' => 'nullable|integer',
            'vendor_id' => 'nullable|string',
            'status' => 'nullable|in:pending,approved,rejected',
            'search' => 'nullable|string|max:255',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = Transaction::where('company_id', $companyId)
            ->with('category', 'creator', 'staff:id,name', 'vehicle:id,name,code', 'vendor:id,name');

        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (! empty($validated['vehicle_id'])) {
            $query->where('vehicle_id', $validated['vehicle_id']);
        }

        if (! empty($validated['vendor_id'])) {
            $query->where('vendor_id', $validated['vendor_id']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        // Filter by type
        if (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        // Filter by category
        if (! empty($validated['category_id'])) {
            $query->where('category_id', $validated['category_id']);
        }

        // Filter by payment method
        if (! empty($validated['payment_method'])) {
            $query->where('payment_method', $validated['payment_method']);
        }

        // Filter by date range
        if (! empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }

        if (! empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        // Search in particulars and reference_no
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('particulars', 'like', "%{$search}%")
                    ->orWhere('reference_no', 'like', "%{$search}%");
            });
        }

        $perPage = $validated['per_page'] ?? 20;
        $transactions = $query->orderBy('date', 'desc')
            ->paginate($perPage);

        return response()->json($transactions);
    }

    /**
     * Create a new transaction.
     */
    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'type' => 'required|in:income,expense',
            'amount' => 'required|numeric|min:0.01',
            'category_id' => 'required|string|exists:categories,id',
            'date' => 'required|date_format:Y-m-d',
            'payment_method' => 'nullable|string|max:100',
            'particulars' => 'nullable|string|max:1000',
            'reference_no' => 'nullable|string|max:100',
            'attachment_url' => 'nullable|url',
            'bank_account_id' => 'nullable|string',
            'status' => 'nullable|string',
            // Scoped to the company, as vehicle_id already was: an unscoped
            // exists rule accepts a staff id from any other company and ties
            // the entry to someone who doesn't work here.
            'staff_id' => ['nullable', 'string', Rule::exists('staff', 'id')->where('company_id', $companyId)],
            'vehicle_id' => ['nullable', 'integer', Rule::exists('fixed_assets', 'id')->where('company_id', $companyId)],
            // Same company scoping as staff_id: an unscoped exists rule would
            // accept a supplier belonging to another tenant.
            'vendor_id' => ['nullable', 'string', Rule::exists('vendors', 'id')->where('company_id', $companyId)],
        ]);

        $validated['company_id'] = $companyId;
        $validated['created_by_id'] = $request->user()->id;

        if ($validated['type'] === 'expense') {
            app(PaymentBalanceService::class)
                ->assertSufficient($companyId, $validated['payment_method'] ?? null, (float) $validated['amount']);
        }

        $transaction = Transaction::create($validated);
        $transaction->load('category', 'creator', 'vendor:id,name');

        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_TRANSACTIONS, ucfirst($transaction->type).' transaction created', [
            'Type' => $transaction->type,
            'Amount' => number_format((float) $transaction->amount, 2),
            'Date' => $transaction->date,
            'Category' => optional($transaction->category)->name,
            'Payment method' => $transaction->payment_method,
            'Supplier' => optional($transaction->vendor)->name,
            'Particulars' => $transaction->particulars,
            'Created by' => $request->user()->name ?? $request->user()->email,
        ]);

        return response()->json($transaction, 201);
    }

    /**
     * Update a transaction or change its status.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $transaction = Transaction::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'type' => 'sometimes|required|in:income,expense',
            'amount' => 'sometimes|required|numeric|min:0.01',
            'category_id' => 'sometimes|required|string|exists:categories,id',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'particulars' => 'sometimes|nullable|string|max:1000',
            'reference_no' => 'sometimes|nullable|string|max:100',
            'attachment_url' => 'sometimes|nullable|url',
            'bank_account_id' => 'sometimes|nullable|string',
            'status' => 'sometimes|string',
            'staff_id' => ['sometimes', 'nullable', 'string', Rule::exists('staff', 'id')->where('company_id', $companyId)],
            'vehicle_id' => ['sometimes', 'nullable', 'integer', Rule::exists('fixed_assets', 'id')->where('company_id', $companyId)],
            'vendor_id' => ['sometimes', 'nullable', 'string', Rule::exists('vendors', 'id')->where('company_id', $companyId)],
        ]);

        $transaction->update($validated);
        $transaction->load('category', 'creator', 'staff:id,name', 'vehicle:id,name,code', 'vendor:id,name');

        return response()->json($transaction);
    }

    /**
     * Delete a single transaction.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $transaction = Transaction::where('company_id', $companyId)
            ->findOrFail($id);

        $moduleKey = $transaction->type === 'income' ? 'income' : 'expenses';
        if (! $request->user()->hasFeatureAccess($companyId, $moduleKey, 'delete')) {
            return response()->json([
                'message' => "You do not have permission to delete {$moduleKey} entries.",
            ], 403);
        }

        $transaction->deletionReason = $request->input('reason');
        $transaction->delete();

        return response()->json(['message' => 'Transaction deleted successfully']);
    }

    /**
     * Delete multiple transactions by IDs.
     */
    public function approve(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $txn = Transaction::where('company_id', $companyId)->with('category')->findOrFail($id);
        if (! $this->mayApprove($request, $companyId, $txn->type)) {
            return response()->json(['message' => self::noApprovePermission($txn->type)], 403);
        }
        $txn->updateQuietly([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $txn->writeEntryLog('approved');
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_TRANSACTIONS, ucfirst($txn->type).' approved', [
            'Amount' => number_format((float) $txn->amount, 2),
            'Category' => optional($txn->category)->name,
            'Approved by' => $request->user()->name ?? $request->user()->email,
        ], '#22c55e');

        return response()->json($txn->fresh());
    }

    /**
     * Approve many entries in one request.
     *
     * The page used to fire one PUT per entry through Promise.all. With a
     * write limit of 60/min and companies carrying hundreds of pending rows,
     * most of the burst came back 429 and the user was left half-approved with
     * "some approvals failed" — the worst possible outcome for an approval
     * action, because the books end up in a state nobody chose.
     *
     * One request, one transaction: either the batch lands or it doesn't.
     */
    public function batchApprove(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'required|string',
        ]);

        $transactions = Transaction::where('company_id', $companyId)
            ->whereIn('id', $validated['ids'])
            ->where(function ($q) {
                // Approving an already-approved row would rewrite its approver
                // and timestamp, and log a second approval that never happened.
                $q->whereNull('status')->orWhere('status', 'pending');
            })
            ->with('category')
            ->get();

        if ($transactions->isEmpty()) {
            return response()->json(['approved' => 0, 'message' => 'Nothing pending to approve.']);
        }

        // Per-type feature check, matching batchDelete: a user allowed to
        // approve income is not automatically allowed to approve expenses.
        //
        // The module is `expenses`, plural — `expense` is the transaction type,
        // and no grant is ever written under that name. Asking for it meant the
        // check could only ever fail, so bulk verify was refused for everyone
        // whose access comes from grants rather than from being a super admin,
        // while verifying the same rows one at a time worked.
        foreach (['income' => 'income', 'expense' => 'expenses'] as $type => $feature) {
            $has = $transactions->contains(fn ($t) => $type === 'income' ? $t->type === 'income' : $t->type !== 'income');
            if ($has && ! $request->user()->hasFeatureAccess($companyId, $feature, 'approve')) {
                return response()->json([
                    'message' => "You do not have permission to approve {$type} entries.",
                ], 403);
            }
        }

        $now = now();
        $userId = $request->user()->id;

        DB::transaction(function () use ($transactions, $now, $userId) {
            foreach ($transactions as $txn) {
                $txn->updateQuietly([
                    'status' => 'approved',
                    'approved_by' => $userId,
                    'approved_at' => $now,
                ]);
                $txn->writeEntryLog('approved');
            }
        });

        // One Slack message for the batch rather than one per entry — the old
        // path would have posted a hundred notifications.
        app(SlackNotifier::class)->notifyForCompanyId(
            $companyId,
            SlackNotifier::MODULE_TRANSACTIONS,
            $transactions->count().' entries approved',
            [
                'Total' => number_format((float) $transactions->sum('amount'), 2),
                'Approved by' => $request->user()->name ?? $request->user()->email,
            ],
            '#22c55e',
        );

        return response()->json([
            'approved' => $transactions->count(),
            'ids' => $transactions->pluck('id'),
        ]);
    }

    public function reject(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $txn = Transaction::where('company_id', $companyId)->with('category')->findOrFail($id);
        if (! $this->mayApprove($request, $companyId, $txn->type)) {
            return response()->json(['message' => self::noApprovePermission($txn->type)], 403);
        }
        $txn->updateQuietly([
            'status' => 'rejected',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $txn->writeEntryLog('rejected', [], $request->input('reason'));
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_TRANSACTIONS, ucfirst($txn->type).' rejected', [
            'Amount' => number_format((float) $txn->amount, 2),
            'Category' => optional($txn->category)->name,
            'Rejected by' => $request->user()->name ?? $request->user()->email,
        ], '#ef4444');

        return response()->json($txn->fresh());
    }

    public function batchDelete(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|string',
        ]);

        $transactions = Transaction::where('company_id', $companyId)
            ->whereIn('id', $validated['ids'])
            ->get(['id', 'type']);

        $needsIncomeDelete = $transactions->contains(fn ($t) => $t->type === 'income');
        $needsExpenseDelete = $transactions->contains(fn ($t) => $t->type !== 'income');

        if ($needsIncomeDelete && ! $request->user()->hasFeatureAccess($companyId, 'income', 'delete')) {
            return response()->json(['message' => 'You do not have permission to delete income entries.'], 403);
        }
        if ($needsExpenseDelete && ! $request->user()->hasFeatureAccess($companyId, 'expenses', 'delete')) {
            return response()->json(['message' => 'You do not have permission to delete expense entries.'], 403);
        }

        $deleted = Transaction::where('company_id', $companyId)
            ->whereIn('id', $transactions->pluck('id'))
            ->delete();

        return response()->json([
            'message' => "{$deleted} transaction(s) deleted successfully",
            'deleted_count' => $deleted,
        ]);
    }
}
