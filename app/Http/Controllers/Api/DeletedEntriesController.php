<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EntryLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Backs the admin-only "Deleted Entries" page.
 *
 * Reads from `entry_logs` (which the LogsChangesToEntryLog trait populates
 * for every model) and surfaces rows where `action` is one of:
 *   - `deleted`   — row was hard-deleted via destroy()
 *   - `cancelled` — soft-cancel via status update (e.g. COD cashout reject)
 *   - `rejected`  — explicit rejection action
 *
 * The original row's snapshot lives in `field_changes`. The user-supplied
 * "why are you deleting this?" reason lives in `notes`.
 */
class DeletedEntriesController extends Controller
{
    private const REMOVAL_ACTIONS = ['deleted', 'cancelled', 'rejected'];

    public function index(Request $request, string $companyId): JsonResponse
    {
        $this->ensureAdmin($request, $companyId);

        $validated = $request->validate([
            'module' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:100'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = EntryLog::query()
            ->where('company_id', $companyId)
            ->with('performedByUser:id,name,email');

        if (! empty($validated['action'])) {
            $query->where('action', $validated['action']);
        } else {
            $query->whereIn('action', self::REMOVAL_ACTIONS);
        }

        if (! empty($validated['module'])) {
            $query->where('module', $validated['module']);
        }

        if (! empty($validated['start_date'])) {
            $query->whereDate('created_at', '>=', $validated['start_date']);
        }

        if (! empty($validated['end_date'])) {
            $query->whereDate('created_at', '<=', $validated['end_date']);
        }

        if (! empty($validated['search'])) {
            $term = '%' . $validated['search'] . '%';
            $query->where(function ($q) use ($term) {
                $q->where('entry_id', 'like', $term)
                    ->orWhere('performed_by_name', 'like', $term)
                    ->orWhere('notes', 'like', $term);
            });
        }

        $perPage = (int) ($validated['per_page'] ?? 25);

        $page = $query->orderBy('created_at', 'desc')->paginate($perPage);

        $page->getCollection()->transform(fn (EntryLog $log) => $this->shape($log));

        return response()->json($page);
    }

    /**
     * Distinct module list — used to populate the page's filter dropdown
     * with only modules that actually have removed rows.
     */
    public function modules(Request $request, string $companyId): JsonResponse
    {
        $this->ensureAdmin($request, $companyId);

        $rows = EntryLog::query()
            ->where('company_id', $companyId)
            ->whereIn('action', self::REMOVAL_ACTIONS)
            ->select('module')
            ->groupBy('module')
            ->orderBy('module')
            ->pluck('module');

        return response()->json($rows);
    }

    /**
     * Update (or backfill) the reason text on an existing audit-log row.
     *
     * Entry logs are otherwise immutable (the model throws on `updating`),
     * but the reason — stored in `notes` — is metadata about the admin's
     * action rather than a record of what changed in the data, so we
     * allow it to be edited via raw query. The bypass is deliberately
     * scoped to a single column.
     */
    public function updateReason(Request $request, string $companyId, string $logId): JsonResponse
    {
        $this->ensureAdmin($request, $companyId);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $log = EntryLog::query()
            ->where('company_id', $companyId)
            ->whereIn('action', self::REMOVAL_ACTIONS)
            ->findOrFail($logId);

        DB::table('entry_logs')
            ->where('id', $log->id)
            ->update(['notes' => $data['reason'] ?: null]);

        return response()->json(['message' => 'Reason updated', 'reason' => $data['reason'] ?: null]);
    }

    /**
     * Best-effort restore.
     *
     * For status=cancelled/rejected rows, we look up the source row (it's
     * still in its table) and flip the status back to its pre-action value
     * from the snapshot.
     *
     * For hard-deleted rows we re-INSERT from the snapshot. Side effects
     * created by the original delete (journal entry reversals, advance
     * recoveries, daily-cash payments) are NOT replayed automatically —
     * the response surfaces a `caveats` array so the UI can warn the user
     * that follow-up cleanup may be required.
     */
    public function restore(Request $request, string $companyId, string $logId): JsonResponse
    {
        $this->ensureAdmin($request, $companyId);

        $log = EntryLog::query()
            ->where('company_id', $companyId)
            ->whereIn('action', self::REMOVAL_ACTIONS)
            ->findOrFail($logId);

        $modelClass = $this->resolveModelClass($log->module);
        if (! $modelClass) {
            return response()->json([
                'message' => "No model registered for module \"{$log->module}\". Restore not supported.",
            ], 422);
        }

        $snapshot = is_array($log->field_changes) ? $log->field_changes : [];
        if (empty($snapshot)) {
            return response()->json([
                'message' => 'This log row has no snapshot — nothing to restore from.',
            ], 422);
        }

        // Cancel-style action — the original row is still in the table.
        if (in_array($log->action, ['cancelled', 'rejected'], true)) {
            $row = $modelClass::query()->where('company_id', $companyId)->find($log->entry_id);
            if (! $row) {
                return response()->json([
                    'message' => 'Original row no longer exists. Re-create it manually.',
                ], 422);
            }
            $row->update(['status' => $snapshot['status'] ?? 'pending']);
            return response()->json([
                'message' => 'Restored — status reverted to ' . ($snapshot['status'] ?? 'pending'),
                'row' => $row->fresh(),
                'caveats' => [],
            ]);
        }

        // Hard-delete — re-insert.
        // Guard against creating a duplicate if a row with the same id was
        // re-inserted between the delete and this restore call.
        if ($modelClass::query()->where('company_id', $companyId)->where('id', $log->entry_id)->exists()) {
            return response()->json([
                'message' => 'A row with this id already exists. Restore aborted to avoid overwriting it.',
            ], 422);
        }

        $caveats = [];
        try {
            DB::transaction(function () use ($modelClass, $snapshot, $log) {
                /** @var \Illuminate\Database\Eloquent\Model $model */
                $model = new $modelClass();
                foreach ($snapshot as $col => $val) {
                    $model->setAttribute($col, $val);
                }
                // Force the original id so the snapshot stays addressable.
                $model->setAttribute($model->getKeyName(), $log->entry_id);
                $model->saveQuietly();
            });
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Restore failed: ' . $e->getMessage(),
            ], 422);
        }

        // Modules whose original delete had ledger / cash side-effects that
        // restore can't replay — flag for follow-up.
        $sideEffects = [
            'transactions' => 'The reversed journal entries are NOT recreated. Re-post manually if needed.',
            'salary_payments' => 'Advance recoveries and salary journal entries are NOT recreated.',
            'advance_payments' => 'Linked salary recoveries are NOT recreated.',
            'cod_cashouts' => 'Posted COD ledger entries are NOT recreated.',
            'daily_collections' => 'The auto-created daily-cash payment is NOT recreated.',
            'daily_cash_payments' => 'Linked transaction posting is NOT recreated.',
        ];
        if (isset($sideEffects[$log->module])) {
            $caveats[] = $sideEffects[$log->module];
        }

        return response()->json([
            'message' => 'Restored',
            'caveats' => $caveats,
        ]);
    }

    /**
     * Shape a raw entry-log row for the API response.
     */
    private function shape(EntryLog $log): array
    {
        $snapshot = is_array($log->field_changes) ? $log->field_changes : [];
        return [
            'id' => $log->id,
            'module' => $log->module,
            'action' => $log->action,
            'entry_id' => $log->entry_id,
            'reason' => $log->notes,
            'performed_by' => $log->performed_by,
            'performed_by_name' => $log->performed_by_name
                ?? $log->performedByUser?->name,
            'created_at' => $log->created_at,
            'snapshot' => $snapshot,
            'summary' => $this->summary($log->module, $snapshot),
            'restorable' => $this->isRestorable($log->module),
        ];
    }

    /**
     * Pull a one-line, human-readable description out of the snapshot.
     * Falls back to entry_id when no obvious fields are present.
     */
    private function summary(string $module, array $snapshot): string
    {
        $candidates = [
            ['vendor_name', 'date', 'cashout_amount'],
            ['staff_name', 'month', 'net_amount'],
            ['name', 'amount', 'date'],
            ['description', 'amount', 'date'],
            ['title', 'amount'],
            ['name', 'code'],
            ['name'],
            ['description'],
        ];
        foreach ($candidates as $combo) {
            $hits = [];
            foreach ($combo as $key) {
                if (array_key_exists($key, $snapshot) && $snapshot[$key] !== null && $snapshot[$key] !== '') {
                    $hits[] = (string) $snapshot[$key];
                }
            }
            if (! empty($hits)) {
                return implode(' · ', $hits);
            }
        }
        return $module . ' #' . substr((string) ($snapshot['id'] ?? ''), 0, 8);
    }

    private function isRestorable(string $module): bool
    {
        return $this->resolveModelClass($module) !== null;
    }

    /**
     * Map a log `module` value (snake-case plural of the model class name,
     * unless the model overrode it via $entryLogModule) back to a model
     * class. Anything we don't know we surface as non-restorable.
     */
    private function resolveModelClass(string $module): ?string
    {
        static $map = [
            'transactions' => \App\Models\Transaction::class,
            'salary_payments' => \App\Models\SalaryPayment::class,
            'advance_payments' => \App\Models\AdvancePayment::class,
            'daily_cash_payments' => \App\Models\DailyCashPayment::class,
            'daily_collections' => \App\Models\DailyCollection::class,
            'cod_cashouts' => \App\Models\CodCashout::class,
            'payments' => \App\Models\Payment::class,
            'vendors' => \App\Models\Vendor::class,
            'customers' => \App\Models\Customer::class,
            'staff' => \App\Models\Staff::class,
            'fixed_assets' => \App\Models\FixedAsset::class,
            'fixed_asset_categories' => \App\Models\FixedAssetCategory::class,
            'categories' => \App\Models\Category::class,
            'attendances' => \App\Models\Attendance::class,
            'leave_requests' => \App\Models\LeaveRequest::class,
            'complaints' => \App\Models\Complaint::class,
        ];
        return $map[$module] ?? null;
    }

    private function ensureAdmin(Request $request, string $companyId): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }
        if ($user->role === 'super_admin') return;
        if ($user->role === 'company_admin' && $user->hasCompanyAccess($companyId)) return;
        abort(403, 'Deleted Entries are restricted to company admins.');
    }
}
