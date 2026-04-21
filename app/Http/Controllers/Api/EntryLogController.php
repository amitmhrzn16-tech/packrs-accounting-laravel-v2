<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EntryLog;
use Illuminate\Http\Request;

class EntryLogController extends Controller
{
    /**
     * List entry logs filtered by module, entry_id, company_id
     */
    public function index(Request $request)
    {
        $query = EntryLog::query();

        if ($request->has('module')) {
            $query->where('module', $request->module);
        }

        if ($request->has('entry_id')) {
            $query->where('entry_id', $request->entry_id);
        }

        if ($request->has('company_id')) {
            $query->where('company_id', $request->company_id);
        }

        $logs = $query->orderBy('created_at', 'desc')
            ->with('performedByUser', 'company')
            ->paginate(50);

        return response()->json($logs);
    }
}
