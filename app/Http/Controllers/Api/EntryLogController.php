<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EntryLog;
use Illuminate\Http\Request;

class EntryLogController extends Controller
{
    /**
     * List entry logs with filters. Used both for per-entry history (the
     * EntryLogDialog passes `entry_id`) and the top-level audit log page
     * (passes `company_id` plus optional module / action / performed_by /
     * date range).
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'module' => 'nullable|string|max:100',
            'entry_id' => 'nullable|string|max:100',
            'company_id' => 'nullable|string|max:100',
            'action' => 'nullable|string|max:50',
            'performed_by' => 'nullable|string|max:100',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = EntryLog::query();

        if (! empty($validated['module'])) {
            $query->where('module', $validated['module']);
        }
        if (! empty($validated['entry_id'])) {
            $query->where('entry_id', $validated['entry_id']);
        }
        if (! empty($validated['company_id'])) {
            $query->where('company_id', $validated['company_id']);
        }
        if (! empty($validated['action'])) {
            $query->where('action', $validated['action']);
        }
        if (! empty($validated['performed_by'])) {
            $query->where('performed_by', $validated['performed_by']);
        }
        if (! empty($validated['start_date'])) {
            $query->whereDate('created_at', '>=', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDate('created_at', '<=', $validated['end_date']);
        }

        $logs = $query->orderBy('created_at', 'desc')
            ->with('performedByUser:id,name,email', 'company:id,name')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return response()->json($logs);
    }

    /**
     * Returns the distinct module + action values seen in the audit log
     * for a company, plus the set of users who've performed actions, so
     * the audit log page can populate its filter dropdowns without
     * loading every row.
     */
    public function facets(Request $request, string $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $modules = EntryLog::where('company_id', $companyId)
            ->whereNotNull('module')
            ->distinct()
            ->orderBy('module')
            ->pluck('module');

        $actions = EntryLog::where('company_id', $companyId)
            ->whereNotNull('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        $users = EntryLog::where('company_id', $companyId)
            ->whereNotNull('performed_by')
            ->with('performedByUser:id,name,email')
            ->select('performed_by')
            ->distinct()
            ->get()
            ->map(fn ($l) => [
                'id' => $l->performed_by,
                'name' => $l->performedByUser->name ?? $l->performedByUser->email ?? $l->performed_by,
            ])
            ->values();

        return response()->json([
            'modules' => $modules,
            'actions' => $actions,
            'users' => $users,
        ]);
    }
}
