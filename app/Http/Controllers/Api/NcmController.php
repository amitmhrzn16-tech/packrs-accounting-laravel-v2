<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Models\NcmSyncLog;
use App\Services\Ncm\NcmClient;
use App\Services\Ncm\NcmSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Nepal Can Move vendor-API integration: credentials, manual sync, the pulled
 * orders, and the COD reconciliation view.
 *
 * Read-only against NCM — no endpoint here creates or mutates anything in the
 * vendor portal.
 */
class NcmController extends Controller
{
    public function __construct(
        private readonly NcmSyncService $sync,
        private readonly NcmClient $client,
    ) {}

    /**
     * Current config. The API token is never returned — the model hides it and
     * `has_token` is all the UI needs to show "saved" versus "not set".
     */
    public function config($companyId)
    {
        Company::findOrFail($companyId);

        $config = NcmConfig::where('company_id', $companyId)->first();

        return response()->json($config ? $this->present($config) : []);
    }

    /**
     * Create or update the config.
     *
     * The token is optional on update: the client can't read the stored one
     * back, so an empty field means "leave it alone" rather than "clear it".
     */
    public function updateConfig(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $existing = NcmConfig::where('company_id', $companyId)->first();

        $validated = $request->validate([
            'environment' => 'required|in:demo,production',
            'base_url' => 'nullable|url',
            'orders_path' => 'nullable|string|max:255',
            'orders_from_param' => 'nullable|string|max:64',
            'portal_base_url' => 'nullable|url',
            'portal_login_path' => 'nullable|string|max:255',
            'portal_orders_path' => 'nullable|string|max:255',
            'portal_email' => 'nullable|string|max:255',
            'portal_password' => 'nullable|string',
            'cod_release_threshold' => 'nullable|numeric|min:0',
            'cod_release_auto_ticket' => 'nullable|boolean',
            'orders_to_param' => 'nullable|string|max:64',
            'order_detail_path' => 'nullable|string|max:255',
            'statuses_path' => 'nullable|string|max:255',
            'branches_path' => 'nullable|string|max:255',
            'api_token' => [$existing ? 'nullable' : 'required', 'string', 'max:255'],
            'vendor_email' => 'nullable|email|max:255',
            'status_map' => 'nullable|array',
            'status_map.*' => 'array',
            'status_map.*.*' => 'string|max:100',
            'sync_enabled' => 'required|boolean',
            'sync_frequency' => 'nullable|in:hourly,daily',
        ]);

        if (blank($validated['api_token'] ?? null)) {
            unset($validated['api_token']);
        }

        // Same rule for the portal password: the client can't read it back, so
        // an empty field means "leave it alone", not "clear it".
        if (blank($validated['portal_password'] ?? null)) {
            unset($validated['portal_password']);
        }

        // Default the base URL from the environment so a company that just
        // picks "demo" doesn't have to know the host.
        if (blank($validated['base_url'] ?? null)) {
            $validated['base_url'] = NcmConfig::BASE_URLS[$validated['environment']];
        }

        $config = NcmConfig::updateOrCreate(['company_id' => $companyId], $validated);

        return response()->json($this->present($config));
    }

    /** One cheap authenticated call so the token can be verified before syncing. */
    public function testConnection($companyId)
    {
        Company::findOrFail($companyId);

        $config = NcmConfig::where('company_id', $companyId)->first();
        if (! $config) {
            return response()->json(['message' => 'NCM is not configured for this company.'], 422);
        }

        // Deliberately NOT gated by services.ncm.live_sync. This is a
        // user-initiated diagnostic whose whole job is reporting whether the
        // token and paths work; answering "live calls are disabled" is the one
        // reply it must never give, and it left the flag undiagnosable from the
        // UI on any server whose .env pins it off. The flag governs unattended
        // traffic (the scheduled pull), not a button someone just pressed.
        $result = $this->client->testConnection($config);

        // Still say so, because a working connection plus a disabled scheduler
        // means nothing will actually sync on its own.
        if (! config('services.ncm.live_sync')) {
            $result['warning'] = 'Scheduled and manual syncs are switched off '
                .'(NCM_LIVE_SYNC_ENABLED=false in the server environment). '
                .'This test still ran.';
        }

        return response()->json($result);
    }

    /**
     * Pull a date range and reconcile it. Returns the finished log so the page
     * reports the real outcome rather than an optimistic "triggered".
     */
    public function runSync(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);

        $config = NcmConfig::where('company_id', $companyId)->first();
        if (! $config) {
            return response()->json(['message' => 'NCM is not configured for this company.'], 422);
        }

        if (! config('services.ncm.live_sync')) {
            return response()->json([
                'message' => 'NCM live calls are disabled. Set NCM_LIVE_SYNC_ENABLED=true in the '
                    .'server .env and redeploy (or run `php artisan config:cache`) to enable syncing. '
                    .'Test Connection still works while this is off.',
            ], 422);
        }

        // NCM's API can't list orders, but the vendor portal can — so a date
        // range is pullable again, and this is how history gets backfilled.
        // Without portal credentials there's nothing to pull from, so fall back
        // to re-reading the orders already held, one id at a time.
        if (! filled($config->getRawOriginal('portal_password')) || ! $config->portal_email) {
            $log = $this->sync->refreshKnownOrders($config);

            return response()->json($log->toArray() + [
                'ok' => $log->status !== 'failed',
                'mode' => 'refresh_known_orders',
                'message' => $log->fetched_count === 0
                    ? 'No portal credentials saved, so history cannot be pulled, and no open orders to refresh. '
                        .'Add the NCM portal email and password to backfill past orders.'
                    : "Refreshed {$log->updated_count} of {$log->fetched_count} open order(s). "
                        .'Add portal credentials to backfill history.',
            ], $log->status === 'failed' ? 422 : 200);
        }

        // Default to the last 30 days: NCM settles COD in batches days after
        // delivery, so a same-day window would miss the release on orders
        // already fetched.
        $to = $validated['to'] ?? Carbon::today()->toDateString();
        $from = $validated['from'] ?? Carbon::parse($to)->subDays(
            (int) config('services.ncm.lookback_days', 30)
        )->toDateString();

        $log = $this->sync->sync($config, $from, $to);

        // The order pull says what was delivered; the COD position says what
        // NCM actually owes and has paid. Without the second, "pending" is
        // every order ever delivered. Failure here doesn't fail the sync — the
        // orders are still worth having.
        $codPosition = null;
        try {
            $codPosition = $this->sync->syncCodPosition($config);
            // Then mark the orders each settlement actually paid for. Bounded,
            // so a large backlog is walked over successive runs.
            $codPosition['details'] = $this->sync->syncTransferDetails($config);
        } catch (\Throwable $e) {
            Log::warning('NCM COD position refresh failed', [
                'company_id' => $companyId, 'error' => $e->getMessage(),
            ]);
        }

        return response()->json($log->toArray() + ['cod_position' => $codPosition],
            $log->status === 'failed' ? 422 : 200);
    }

    public function logs($companyId)
    {
        Company::findOrFail($companyId);

        $config = NcmConfig::where('company_id', $companyId)->first();
        if (! $config) {
            return response()->json(['data' => [], 'current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 0]);
        }

        return response()->json(
            NcmSyncLog::where('config_id', $config->id)->orderByDesc('started_at')->paginate(50)
        );
    }

    /** The pulled orders, filterable by bucket / match state / date / text. */
    public function orders(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'bucket' => 'nullable|in:in_transit,cod_pending,released,cancelled,unknown',
            'match_status' => 'nullable|in:matched,mismatched,no_cashout,unmatched',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = NcmOrder::where('company_id', $companyId)
            ->when($validated['bucket'] ?? null, fn ($q, $b) => $q->where('payment_bucket', $b))
            ->when($validated['match_status'] ?? null, fn ($q, $m) => $q->where('match_status', $m))
            ->when($validated['from'] ?? null, fn ($q, $d) => $q->whereDate('order_date', '>=', $d))
            ->when($validated['to'] ?? null, fn ($q, $d) => $q->whereDate('order_date', '<=', $d))
            ->when($validated['search'] ?? null, function ($q, $search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('ncm_order_id', 'like', "%{$search}%")
                        ->orWhere('vendor_order_ref', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_phone', 'like', "%{$search}%");
                });
            });

        return response()->json(
            $query->orderByDesc('order_date')
                ->orderByDesc('created_at')
                ->paginate($validated['per_page'] ?? 25)
        );
    }

    /** Bucket totals: in transit, COD pending release, released, cancelled. */
    public function summary(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);

        return response()->json(
            $this->sync->summary($companyId, $validated['from'] ?? null, $validated['to'] ?? null)
        );
    }

    /** Per-settlement-date NCM released COD vs the COD cashouts on the books. */
    public function reconciliation(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);

        return response()->json([
            'data' => $this->sync->reconciliationRows(
                $companyId,
                $validated['from'] ?? null,
                $validated['to'] ?? null
            ),
        ]);
    }

    /** Config as the client sees it: no token, just whether one is set. */
    private function present(NcmConfig $config): array
    {
        return $config->toArray() + [
            'has_token' => filled($config->getRawOriginal('api_token')),
            'has_portal_password' => filled($config->getRawOriginal('portal_password')),
            // The callback URL to hand to NCM. It embeds the per-company secret,
            // so it is itself a credential — see NcmWebhookController.
            'webhook_url' => $config->webhookUrl(),
            'effective_base_url' => $config->baseUrl(),
            'effective_paths' => [
                'orders' => $config->ordersPath(),
                'order_detail' => $config->orderDetailPath(),
                'statuses' => $config->statusesPath(),
                'branches' => $config->branchesPath(),
            ],
            'status_map_effective' => $config->statusMap(),
        ];
    }
}
