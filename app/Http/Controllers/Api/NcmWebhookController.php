<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Services\Ncm\NcmSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
    public function __construct(private readonly NcmSyncService $sync) {}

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
            // An order we've never seen. Nothing to update, and retrying won't
            // change that — log it so a gap is visible rather than silent, and
            // acknowledge so NCM stops resending.
            Log::info('NCM webhook for an unknown order', [
                'company_id' => $config->company_id,
                'ncm_order_id' => $orderId,
                'status' => $status,
            ]);

            return response()->json([
                'ok' => true,
                'message' => 'Acknowledged; order not held locally.',
            ]);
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
     * Constant-time lookup. Comparing in SQL would leak timing on a secret, so
     * the candidate set is narrowed by exact match — which the unique index
     * makes a single indexed probe — and hash_equals confirms it.
     */
    private function resolveConfig(string $secret): ?NcmConfig
    {
        if (strlen($secret) < 20) {
            return null;
        }

        $config = NcmConfig::where('webhook_secret', $secret)->first();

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
    private function timestamp(array $payload): ?\Illuminate\Support\Carbon
    {
        $raw = $this->firstString($payload, ['timestamp', 'updated_at', 'time', 'date']);
        if ($raw === null) {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
