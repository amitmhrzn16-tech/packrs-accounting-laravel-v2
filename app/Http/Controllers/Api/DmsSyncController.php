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

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => 50,
                'total' => 0,
            ]);
        }

        $logs = DmsSyncLog::where('config_id', $config->id)
            ->orderBy('started_at', 'desc')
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

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json([
                'message' => 'DMS sync is not configured for this company.',
            ], 422);
        }

        $log = DmsSyncLog::create([
            'config_id' => $config->id,
            'sync_type' => 'manual',
            'status' => 'manual_triggered',
            'sync_date' => now()->toDateString(),
            'started_at' => now(),
        ]);

        return response()->json($log, 201);
    }
}
