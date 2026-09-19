<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Rules\CallableUrl;
use App\Services\Integrations\IntegrationSync;
use App\Services\Vendors\VendorShopPuller;
use App\Services\Vendors\VendorShopWebhookNotifier;
use App\Support\IntegrationModules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Manage a company's connections to outside systems.
 *
 * Scoped on company_id in every query, like VendorController — the company in
 * the URL is the only company a request can reach.
 */
class IntegrationController extends Controller
{
    /**
     * What each shop dataset is called on screen.
     *
     * Here rather than in the puller: the puller's business is fetching, and a
     * label is a decision about this UI. Keys that are missing fall back to the
     * dataset key, so adding one to the puller never breaks the settings page.
     */
    private const DATASET_LABELS = [
        VendorShopPuller::DATASET_ORDERS => 'Orders / sales',
        VendorShopPuller::DATASET_PURCHASES => 'Purchase bills',
        VendorShopPuller::DATASET_SUPPLIERS => 'Suppliers',
        VendorShopPuller::DATASET_STOCK => 'Stock on hand',
        VendorShopPuller::DATASET_JOURNALS => 'Shop ledger entries',
        VendorShopPuller::DATASET_TRIAL_BALANCE => 'Shop trial balance',
    ];

    public function __construct(
        private readonly IntegrationSync $sync,
        private readonly VendorShopWebhookNotifier $webhooks,
        private readonly VendorShopPuller $shop,
    ) {}

    /** The module catalogue, so the UI doesn't hardcode its own copy. */
    public function modules(Request $request, string $companyId): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $modules = [];
        foreach (IntegrationModules::all() as $key => $definition) {
            $modules[] = ['key' => $key, 'label' => $definition['label'], 'match_on' => $definition['match_on']];
        }

        // The shop datasets ride along rather than getting an endpoint of
        // their own: both answer the same question the settings screen asks —
        // what can this connection carry — and one round trip keeps the two
        // lists from being drawn from different moments.
        return response()->json([
            'data' => $modules,
            'shop_datasets' => array_map(
                fn (string $key) => ['key' => $key, 'label' => self::DATASET_LABELS[$key] ?? $key],
                VendorShopPuller::DATASETS,
            ),
        ]);
    }

    public function index(Request $request, string $companyId): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connections = IntegrationConnection::query()
            ->where('company_id', $companyId)
            ->with('vendor:id,name')
            ->orderBy('name')
            ->get()
            ->map(fn (IntegrationConnection $c) => $this->present($c));

        return response()->json(['data' => $connections]);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $data = $request->validate($this->rules(true, $companyId));

        $signingSecret = IntegrationConnection::newSecret();

        $connection = IntegrationConnection::create($data + [
            'company_id' => $companyId,
            'signing_secret' => $signingSecret,
            'created_by' => $request->user()->id,
        ]);

        // The only time the signing secret is ever returned. It is not
        // recoverable afterwards — rotate to get a new one.
        return response()->json(
            $this->present($connection) + ['signing_secret' => $signingSecret],
            201
        );
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);
        $connection->update($request->validate($this->rules(false, $companyId)));

        return response()->json($this->present($connection->fresh()));
    }

    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $this->find($companyId, $id)->delete();

        return response()->json(['message' => 'Connection removed.']);
    }

    /**
     * Issue new secrets. Both change together: the URL secret is what
     * identifies the caller and the signing secret is what proves it, so
     * rotating one while leaving the other is a half-measure that reads as
     * safer than it is.
     */
    public function rotate(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);
        $signingSecret = IntegrationConnection::newSecret();

        $connection->update([
            'inbound_secret' => IntegrationConnection::newSecret(),
            'signing_secret' => $signingSecret,
        ]);

        return response()->json(
            $this->present($connection->fresh()) + ['signing_secret' => $signingSecret]
        );
    }

    /**
     * Pull now, rather than waiting for the schedule.
     *
     * Two pulls sit behind one button. The module sync reads a partner that
     * speaks our protocol; the shop pull reads a vendor's shop through its own
     * admin API. A connection commonly has one and not the other, and asking
     * somebody to know which kind of pull they wanted would only ever produce
     * the wrong answer half the time — so whichever is configured runs.
     */
    public function pull(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);

        $modulesReady = $connection->is_active && $connection->pull_enabled;
        $shopBlocked = $this->shop->refusal($connection);

        if (! $modulesReady && $shopBlocked !== null) {
            // The shop's reason is the specific one — "no token stored" beats
            // "pull is off" for somebody trying to work out what to fix.
            return response()->json([
                'message' => $connection->shop_pull_enabled
                    ? $shopBlocked
                    : 'Pull is switched off for this connection.',
            ], 422);
        }

        $pulled = 0;
        $failed = 0;
        $datasets = [];

        if ($modulesReady) {
            $result = $this->sync->pull($connection);
            $pulled += $result['pulled'];
            $failed += $result['failed'];
        }

        if ($shopBlocked === null) {
            $result = $this->shop->pull($connection);
            $pulled += $result['pulled'];
            $failed += $result['failed'];
            $datasets = $result['datasets'];
        }

        return response()->json([
            'message' => "Pulled {$pulled} record(s).",
            'pulled' => $pulled,
            'failed' => $failed,
            // Per dataset, so the UI can say what actually came back rather
            // than a total that hides an empty stock list.
            'datasets' => $datasets,
        ]);
    }

    public function events(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);

        $events = IntegrationEvent::query()
            ->where('connection_id', $connection->id)
            ->where('company_id', $companyId)
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($events);
    }

    private function rules(bool $creating, string $companyId): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return [
            'name' => "{$required}|string|max:255",
            // Scoping a connection to a vendor is what lets a vendor's own shop
            // system read its statements — and it may only ever see that
            // vendor's money, so the vendor must belong to this company.
            'vendor_id' => [
                'nullable', 'uuid',
                Rule::exists('vendors', 'id')->where('company_id', $companyId),
            ],
            'target_url' => ['nullable', 'url', 'max:2048', new CallableUrl],
            // Where their receiver listens. Left blank we derive it from
            // target_url, so most connections never set this.
            'webhook_url' => ['nullable', 'url', 'max:2048', new CallableUrl],
            'modules' => 'nullable|array',
            'modules.*' => ['string', Rule::in(IntegrationModules::keys())],
            // A staff token for the shop's own admin API. Write-only: it is
            // never returned, the same rule signing_secret follows, so the UI
            // shows whether one is stored and never what it is.
            'shop_token' => 'nullable|string|max:2048',
            'shop_pull_enabled' => 'boolean',
            // Null means every dataset. A shop that only wants its ledger read
            // narrows it here.
            'shop_pull_datasets' => 'nullable|array',
            'shop_pull_datasets.*' => ['string', Rule::in(VendorShopPuller::DATASETS)],
            'push_enabled' => 'boolean',
            'pull_enabled' => 'boolean',
            'webhook_enabled' => 'boolean',
            // Null means all five. A shop that only books settlements narrows
            // it here rather than receiving per-parcel traffic it discards.
            'webhook_events' => 'nullable|array',
            'webhook_events.*' => ['string', Rule::in(VendorShopWebhookNotifier::EVENTS)],
            'is_active' => 'boolean',
        ];
    }

    private function find(string $companyId, string $id): IntegrationConnection
    {
        return IntegrationConnection::query()
            ->where('company_id', $companyId)
            ->findOrFail($id);
    }

    private function authorizeCompany(Request $request, string $companyId): void
    {
        if (! $request->user()?->hasCompanyAccess($companyId)) {
            abort(403, 'Unauthorized');
        }
    }

    /** @return array<string, mixed> */
    /**
     * Issue a one-time pairing link for this connection.
     *
     * Hands back a URL the other system calls once to collect its credentials,
     * so the long-lived token never has to be read off a screen and typed into
     * another app — which is where secrets end up in chat threads and tickets.
     *
     * Any previously issued link stops working: two live links means two people
     * each believe they hold the one that counts.
     */
    public function setupLink(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $connection = $this->find($companyId, $id);

        $connection->issueSetupToken();

        return response()->json([
            'setup_url' => $connection->setupUrl(),
            'expires_at' => $connection->setup_token_expires_at,
            'expires_in_hours' => IntegrationConnection::SETUP_TTL_HOURS,
            'vendor_name' => $connection->vendor?->name,
            // Said plainly, because the link is only worth anything until it is
            // used and the UI should say so where somebody is about to send it.
            'note' => 'Single use. Anyone holding this link can collect the credentials once, '
                .'so send it the way you would send a password.',
        ], 201);
    }

    private function present(IntegrationConnection $connection): array
    {
        return [
            'id' => $connection->id,
            'name' => $connection->name,
            // Which vendor this connection speaks for. Without it the UI shows
            // a live token with no indication of whose data it can read, which
            // reads as "not linked to anything".
            'vendor_id' => $connection->vendor_id,
            'vendor_name' => $connection->vendor?->name,
            'target_url' => $connection->target_url,
            'webhook_url' => $connection->webhook_url,
            // What we would actually POST to, derived or explicit — so the UI
            // can show the real destination instead of an empty field that
            // nonetheless sends somewhere.
            'webhook_url_effective' => $this->webhooks->webhookUrl($connection),
            'modules' => $connection->syncableModules(),
            'push_enabled' => $connection->push_enabled,
            'pull_enabled' => $connection->pull_enabled,
            'shop_pull_enabled' => $connection->shop_pull_enabled,
            'shop_pull_datasets' => $connection->shop_pull_datasets,
            'has_shop_token' => (string) ($connection->shop_token ?? '') !== '',
            // Why a pull would do nothing, in the words the log would use. A
            // switched-on connection with a missing token otherwise reads as
            // working right up until somebody asks where the data is.
            'shop_pull_blocked_reason' => $this->shop->refusal($connection),
            'webhook_enabled' => $connection->webhook_enabled,
            'webhook_events' => $connection->webhook_events,
            'is_active' => $connection->is_active,
            'last_push_at' => $connection->last_push_at,
            'last_pull_at' => $connection->last_pull_at,
            'last_shop_pull_at' => $connection->last_shop_pull_at,
            'last_webhook_at' => $connection->last_webhook_at,
            'inbound_url' => $connection->inboundUrl(),
            // Enough for the UI to say "a link is outstanding" or "it was
            // claimed on Tuesday" — never the pairing token itself.
            'setup_link_pending' => $connection->setupTokenIsUsable(),
            'setup_link_expires_at' => $connection->setup_token_expires_at,
            'setup_claimed_at' => $connection->setup_claimed_at,
            'inbound_secret_hint' => $connection->maskedInboundSecret(),
            'has_signing_secret' => (string) ($connection->signing_secret ?? '') !== '',
            'created_at' => $connection->created_at,
        ];
    }
}
