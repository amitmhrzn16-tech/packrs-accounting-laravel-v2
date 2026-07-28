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
     * Get DMS sync config for company.
     *
     * The password is never returned — the model hides it, and `has_password`
     * is all the UI needs to show "saved" versus "not set".
     */
    public function config($companyId)
    {
        $company = Company::findOrFail($companyId);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json([]);
        }

        return response()->json($this->present($config));
    }

    /**
     * Create or update DMS sync config.
     *
     * The password is optional on update: the client can't read the stored one
     * back, so an empty field means "leave it alone" rather than "clear it".
     */
    public function updateConfig(Request $request, $companyId)
    {
        $company = Company::findOrFail($companyId);

        $existing = DmsSyncConfig::where('company_id', $companyId)->first();

        $validated = $request->validate([
            'dms_base_url' => 'required|url',
            'dms_login_path' => 'nullable|string|max:255',
            'dms_fetch_path' => 'nullable|string|max:255',
            'dms_username' => 'required|string',
            'dms_password' => [$existing ? 'nullable' : 'required', 'string'],
            'branch_id' => 'required|string',
            'branch_name' => 'nullable|string|max:255',
            'sync_enabled' => 'required|boolean',
        ]);

        if (blank($validated['dms_password'] ?? null)) {
            unset($validated['dms_password']);
        }

        $config = DmsSyncConfig::updateOrCreate(
            ['company_id' => $companyId],
            $validated
        );

        return response()->json($this->present($config));
    }

    /** Config as the client sees it: no credential, just whether one is set. */
    private function present(DmsSyncConfig $config): array
    {
        return $config->toArray() + [
            'has_password' => filled($config->getRawOriginal('dms_password')),
        ];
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
     * Trigger a manual sync: log in to the DMS, pull the date's deliveries, and
     * reconcile them. Returns the finished log so the page can report the real
     * outcome rather than an optimistic "triggered".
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

        // The kill switch stays, but it now defaults ON: the endpoints are no
        // longer hardcoded placeholders — they come from the company's config —
        // so there's a real call to make. Set DMS_LIVE_SYNC_ENABLED=false to
        // stop the app touching the DMS host at all.
        if (! config('services.dms.live_sync')) {
            return response()->json([
                'message' => 'DMS live sync is switched off. Set DMS_LIVE_SYNC_ENABLED=true in the '
                    .'server .env and redeploy (or run `php artisan config:cache`) to enable it. '
                    .'This is a server environment setting, not a company module toggle.',
            ], 422);
        }

        if (blank($config->getRawOriginal('dms_password'))) {
            return response()->json([
                'message' => 'DMS password is not set. Save the credentials before running a sync.',
            ], 422);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $date = $validated['date'] ?? now()->toDateString();

        $log = app(\App\Services\Dms\DmsSyncService::class)->sync($config, $date, 'manual');

        // A DMS that's unreachable or misconfigured is a recorded failure, not
        // a gateway error: the log carries the reason and the page renders it
        // like any other run.
        return response()->json(
            $log->load('dmsSyncedTransactions'),
            $log->status === 'failed' ? 200 : 201,
        );
    }
}
