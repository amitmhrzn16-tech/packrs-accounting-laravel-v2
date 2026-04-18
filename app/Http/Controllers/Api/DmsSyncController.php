<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncLog;
use App\Models\Company;
use Illuminate\Http\Request;

class DmsSyncController extends Controller
{
    /**
     * Get DMS sync config for company
     */
    public function config($companyId)
    {
        $company = Company::findOrFail($companyId);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        return response()->json($config ?? []);
    }

    /**
     * Create or update DMS sync config
     */
    public function updateConfig(Request $request, $companyId)
    {
        $company = Company::findOrFail($companyId);

        $validated = $request->validate([
            'dms_base_url' => 'required|url',
            'dms_username' => 'required|string',
            'dms_password' => 'required|string',
            'branch_id' => 'required|string',
            'sync_enabled' => 'required|boolean',
        ]);

        $config = DmsSyncConfig::updateOrCreate(
            ['company_id' => $companyId],
            $validated
        );

        return response()->json($config);
    }

    /**
     * List sync logs paginated
     */
    public function logs($companyId)
    {
        $company = Company::findOrFail($companyId);

        $logs = DmsSyncLog::where('company_id', $companyId)
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return response()->json($logs);
    }

    /**
     * Trigger manual sync
     * Placeholder - just create a log entry with status 'manual_triggered'
     */
    public function runSync($companyId)
    {
        $company = Company::findOrFail($companyId);

        $log = DmsSyncLog::create([
            'company_id' => $companyId,
            'status' => 'manual_triggered',
            'message' => 'Manual sync triggered by user',
            'records_processed' => 0,
        ]);

        return response()->json($log, 201);
    }
}
