<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Services\Ncm\NcmClient;
use App\Services\Ncm\NcmSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Receives NCM delivery-status callbacks.
 *
 * NCM publishes no bulk order-list endpoint, so this is how order state reaches
 * us: NCM POSTs each status change as it happens.
 *
 * Authentication is the secret in the URL. NCM sends no signature, token or
 * shared header — its own reference handler is `permission_callback =>
 * __return_true`, i.e. it accepts anything from anyone — so a secret path is
 * the only thing available to prove a callback is really for this company.
 * That makes the URL itself a credential: it is shown once per company, can be
 * rotated, and should be treated like a password.
 *
 * Payload, matching what NCM's own client expects:
 *   { "order_id": "...", "status": "...", "timestamp": "...", "test": true? }
 *
 * Responses are deliberately forgiving. A webhook sender retries on non-2xx,
 * so anything that a retry cannot fix — an unknown order, an unmappable status
 * — is recorded and acknowledged rather than bounced into a retry loop. Only a
 * bad secret (401) and a malformed body (422) are refused.
 */
class NcmWebhookController extends Controller
{
    public function __construct(
        private readonly NcmSyncService $sync,
        private readonly NcmClient $client,
    ) {}

    public function handle(Request $request, string $secret): JsonResponse
    {
        $config = $this->resolveConfig($secret);

        if (! $config) {
            // Deliberately vague: a probe shouldn't learn whether a secret
            // exists, only that this one doesn't work.
            return response()->json(['message' => 'Unknown webhook endpoint.'], 401);
        }

        $config->forceFill(['webhook_last_received_at' => now()])->save();

        $payload = $request->all();

        // NCM pings the URL to check it's reachable before/while registering.
        if ($request->boolean('test') || ! empty($payload['test'])) {
            return response()->json(['ok' => true, 'message' => 'Webhook reachable.']);
        }

        $orderId = $this->firstString($payload, ['order_id', 'orderid', 'id', 'ncm_order_id']);
        $status = $this->firstString($payload, ['status', 'order_status', 'last_delivery_status']);

        if ($orderId === null || $status === null) {
            return response()->json([
                'message' => 'order_id and status are required.',
            ], 422);
        }

        $order = NcmOrder::where('company_id', $config->company_id)
            ->where('ncm_order_id', $orderId)
            ->first();

        if (! $order) {
            // First time we've heard of this order. Since NCM has no list
            // endpoint, the callback IS the intake — dropping it would mean the
            // order never exists here at all. Create it, and fill in the detail
            // a status callback doesn't carry (COD, charges, customer) with the
            // one read NCM does offer: a lookup by id.
            $order = $this->createFromCallback($config, $orderId, $status);

            if (! $order) {
                return response()->json([
                    'ok' => true,
                    'message' => 'Acknowledged; order could not be recorded.',
                ]);
            }
        }

        $bucket = $this->sync->classify($status, $config->statusMap());

        $order->fill([
            'ncm_status' => $status,
            'payment_bucket' => $bucket,
        ]);

        // Stamp the transition times the reconciliation reads, without
        // overwriting one already recorded.
        if ($bucket === NcmOrder::BUCKET_RELEASED && ! $order->released_at) {
            $order->released_at = $this->timestamp($payload) ?? now();
        }
        if ($bucket === NcmOrder::BUCKET_COD_PENDING && ! $order->delivered_at) {
            $order->delivered_at = $this->timestamp($payload) ?? now();
        }

        $order->save();

        return response()->json(['ok' => true, 'bucket' => $bucket]);
    }

    /**
     * Record an order we're hearing about for the first time.
     *
     * Enriched via NCM's by-id lookup where possible. If that call fails — NCM
     * down, token stale — a stub is still written from the callback alone, so
     * the order and its status aren't lost; a later refresh fills in the money.
     */
    private function createFromCallback(NcmConfig $config, string $orderId, string $status): ?NcmOrder
    {
        $record = null;

        try {
            $record = $this->client->fetchOrder($config, $orderId);
        } catch (\Throwable $e) {
            Log::warning('NCM webhook enrichment failed; recording a stub', [
                'company_id' => $config->company_id,
                'ncm_order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            return NcmOrder::create([
                'company_id' => $config->company_id,
                'ncm_order_id' => $orderId,
                'vendor_order_ref' => $record?->vendorRef,
                'customer_name' => $record?->customerName,
                'customer_phone' => $record?->customerPhone,
                'customer_address' => $record?->customerAddress,
                'pickup_branch' => $record?->pickupBranch,
                'destination_branch' => $record?->destinationBranch,
                'cod_amount' => $record?->codAmount ?? 0,
                'delivery_charge' => $record?->deliveryCharge ?? 0,
                'other_charges' => $record?->otherCharges ?? 0,
                'payable_amount' => $record?->payableAmount() ?? 0,
                // The callback's status wins: it's the newer fact.
                'ncm_status' => $status,
                'payment_bucket' => $this->sync->classify($status, $config->statusMap()),
                'order_date' => $record?->orderDate,
                'raw' => $record?->raw ?? [],
                'match_status' => 'unmatched',
            ]);
        } catch (\Throwable $e) {
            // A concurrent callback for the same order can lose the unique-key
            // race; the winner already recorded it.
            Log::info('NCM webhook could not create order', [
                'company_id' => $config->company_id,
                'ncm_order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);

            return NcmOrder::where('company_id', $config->company_id)
                ->where('ncm_order_id', $orderId)
                ->first();
        }
    }

    /**
     * Constant-time lookup. Comparing in SQL would leak timing on a secret, so
     * the candidate set is narrowed by exact match — which the unique index
     * makes a single indexed probe — and hash_equals confirms it.
     */
    private function resolveConfig(string $secret): ?NcmConfig
    {
        if (strlen($secret) < 20) {
            return null;
        }

        $config = NcmConfig::where('webhook_secret_hash', hash('sha256', $secret))->first();

        if (! $config || ! hash_equals((string) $config->webhook_secret, $secret)) {
            return null;
        }

        return $config;
    }

    /** @param array<string, mixed> $payload */
    private function firstString(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key])) {
                $v = trim((string) $payload[$key]);
                if ($v !== '') {
                    return $v;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function timestamp(array $payload): ?Carbon
    {
        $raw = $this->firstString($payload, ['timestamp', 'updated_at', 'time', 'date']);
        if ($raw === null) {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
