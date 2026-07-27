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
    public function runSync(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json([
                'message' => 'DMS sync is not configured for this company.',
            ], 422);
        }

        // The DMS client-API endpoints aren't wired yet, so don't make a live
        // call (it would fail against placeholders and needlessly hit the DMS
        // host). Flip DMS_LIVE_SYNC_ENABLED once HttpDmsClient has the real API.
        if (! config('services.dms.live_sync')) {
            return response()->json([
                'message' => 'DMS live sync is not enabled yet — the DMS API integration is pending.',
            ], 422);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $date = $validated['date'] ?? now()->toDateString();

        $log = app(\App\Services\Dms\DmsSyncService::class)->sync($config, $date, 'manual');

        return response()->json(
            $log->load('dmsSyncedTransactions'),
            $log->status === 'failed' ? 502 : 201,
        );
    }
}
