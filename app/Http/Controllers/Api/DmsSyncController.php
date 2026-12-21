<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncLog;
use App\Models\PaymentMethod;
use App\Models\Vendor;
use App\Services\Dms\DmsProviders;
use App\Services\Dms\DmsCredentialCheck;
use App\Services\Dms\DmsSyncService;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DmsSyncController extends Controller
{
    /**
     * Get DMS sync config for company.
     *
     * The password is never returned — the model hides it, and `has_password`
     * is all the UI needs to show "saved" versus "not set".
     */
    /**
     * The delivery systems this can be wired to.
     *
     * Read before the form renders, so choosing "Packrs TMS" can fill in the
     * paths and auth mode rather than asking an accountant to know them.
     */
    public function providers()
    {
        return response()->json(['data' => array_values(DmsProviders::all())]);
    }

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
            'provider' => ['nullable', Rule::in(DmsProviders::keys())],
            'dms_base_url' => 'required|url',
            'dms_login_path' => 'nullable|string|max:255',
            'dms_fetch_path' => 'nullable|string|max:255',
            'dms_packages_path' => 'nullable|string|max:255',
            'dms_vendors_path' => 'nullable|string|max:255',
            // A DMS that issues a static API key needs no username, so the
            // username requirement relaxes when a key is present.
            'dms_username' => [$request->filled('dms_api_key') ? 'nullable' : 'required', 'string'],
            'dms_password' => [$existing || $request->filled('dms_api_key') ? 'nullable' : 'required', 'string'],
            'dms_api_key' => 'nullable|string',
            'auth_mode' => ['nullable', Rule::in(DmsSyncConfig::AUTH_MODES)],
            'perspective' => ['nullable', Rule::in(DmsSyncConfig::PERSPECTIVES)],
            'branch_id' => 'required|string',
            'branch_name' => 'nullable|string|max:255',
            'sync_enabled' => 'required|boolean',
            // How this connection is read. Without it the transport was
            // decided by the provider, so a connection with API paths and no
            // recognised provider was handed to the scraper.
            'driver' => ['nullable', Rule::in(DmsSyncConfig::DRIVERS)],
            'post_transactions' => 'nullable|boolean',
            // Draft journal entries for each rider's delivered COD, and post a
            // rider's handover against them. Changes how the books read, so
            // it is its own switch, off until someone turns it on.
            'post_rider_settlements' => 'nullable|boolean',
            // Whether this shop books its own sales. Decides one thing: is the
            // courier's payment income here, or the settlement of a receivable
            // those sales already created. The charges are the shop's expense
            // either way.
            'records_own_sales' => 'nullable|boolean',
            'sync_cod_cashouts' => 'nullable|boolean',
            // The vendor's own choice of how a courier's cashout lands here.
            'cashout_sync_mode' => ['nullable', Rule::in(CashoutMirror::MODES)],
            // Must be one the company actually has, or the posted money would
            // land in a bucket that shows up nowhere.
            'cod_payment_method' => [
                'nullable', 'string',
                Rule::exists('payment_methods', 'key')->where('company_id', $companyId),
            ],
            'cod_category_id' => [
                'nullable', 'uuid',
                Rule::exists('categories', 'id')->where('company_id', $companyId),
            ],
            // Where the courier's charges land as an expense. Separate from the
            // income category because they are opposite sides of the P&L, and
            // sending both to one bucket makes the vendor's cost invisible.
            'charge_category_id' => [
                'nullable', 'uuid',
                Rule::exists('categories', 'id')->where('company_id', $companyId),
            ],
        ]);

        // An empty credential field means "leave it alone" rather than "clear
        // it" — the client can't read the stored value back to resubmit it.
        foreach (['dms_password', 'dms_api_key'] as $secret) {
            if (blank($validated[$secret] ?? null)) {
                unset($validated[$secret]);
            }
        }

        // Posting money into the books needs somewhere for it to land.
        if (($validated['post_transactions'] ?? false)
            && blank($validated['cod_category_id'] ?? $existing?->cod_category_id)) {
            return response()->json([
                'message' => 'Pick a category before enabling automatic transaction posting.',
            ], 422);
        }

        /*
         * Fill in what the chosen provider already knows.
         *
         * Only where the operator left the field blank: a path typed by hand
         * is a deliberate override — an install behind a proxy, or a TMS on a
         * non-standard mount — and silently replacing it would be the screen
         * arguing with the person using it.
         */
        $provider = DmsProviders::find($validated['provider'] ?? $existing?->provider);

        if ($provider !== null) {
            foreach ($provider['paths'] as $field => $path) {
                if ($path !== null && blank($validated[$field] ?? null) && blank($existing?->{$field})) {
                    $validated[$field] = $path;
                }
            }

            if ($provider['auth_mode'] !== null && blank($validated['auth_mode'] ?? null)) {
                $validated['auth_mode'] = $provider['auth_mode'];
            }
        }

        $wasRecordingOwnSales = $existing?->records_own_sales;

        $config = DmsSyncConfig::updateOrCreate(
            ['company_id' => $companyId],
            $validated
        );

        // Answering "do you record your own sales?" changes what every past
        // settlement means, not just the next one. The mirror runs on save of a
        // cashout, so without this the shop changes the setting, sees nothing
        // move, and concludes it did not work — which is how it looked before.
        if ($config->records_own_sales !== $wasRecordingOwnSales) {
            $vendor = Vendor::withoutGlobalScopes()
                ->where('portal_company_id', $companyId)
                ->first();

            if ($vendor) {
                app(CashoutMirror::class)->backfillFor($vendor);
            }
        }

        return response()->json($this->present($config));
    }

    /** Config as the client sees it: no credential, just whether one is set. */
    private function present(DmsSyncConfig $config): array
    {
        return $config->toArray() + [
            // Whose sign-in this will be, and what is already known to be
            // wrong with it — from stored configuration, with nothing sent.
            // The DMS being unreachable is exactly when this matters.
            'credential' => DmsCredentialCheck::for($config),
            'has_password' => filled($config->getRawOriginal('dms_password')),
            'has_api_key' => filled($config->getRawOriginal('dms_api_key')),
            // What the outstanding balance means here, so the UI doesn't have
            // to re-derive it from `perspective`.
            'balance_label' => $config->balanceLabel(),
            'commission_transaction_type' => $config->commissionTransactionType(),
            'reconciles_riders' => $config->reconcilesRiders(),
            // The buckets this company can post COD into, so the settings page
            // offers real choices rather than a free-text field.
            'payment_methods' => PaymentMethod::where('company_id', $config->company_id)
                ->where('is_active', true)
                ->orderBy('label')
                ->get(['key', 'label']),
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

        $log = app(DmsSyncService::class)->sync($config, $date, 'manual');

        // A DMS that's unreachable or misconfigured is a recorded failure, not
        // a gateway error: the log carries the reason and the page renders it
        // like any other run.
        return response()->json(
            $log->load('dmsSyncedTransactions'),
            $log->status === 'failed' ? 200 : 201,
        );
    }
}
