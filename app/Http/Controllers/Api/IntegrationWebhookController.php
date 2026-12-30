<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Services\Integrations\IntegrationSync;
use App\Support\IntegrationModules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The endpoint a connected system posts to.
 *
 * Unauthenticated in the Sanctum sense — the caller is a server, not a user —
 * so the URL secret resolves the connection and the HMAC signature proves the
 * caller holds the shared key. Both are checked before a single field of the
 * payload is trusted, and the company is taken from the resolved connection,
 * never from the request. A partner cannot name a company it does not own.
 *
 * Modelled on NcmWebhookController, which does the same secret-in-path trick.
 */
class IntegrationWebhookController extends Controller
{
    public function __construct(private readonly IntegrationSync $sync) {}

    public function handle(Request $request, string $secret): JsonResponse
    {
        $connection = IntegrationConnection::query()
            ->where('inbound_secret_hash', hash('sha256', $secret))
            ->where('is_active', true)
            ->first();

        if ($connection && ! hash_equals((string) $connection->inbound_secret, $secret)) {
            $connection = null;
        }

        // Same response for "no such secret" and "connection switched off", so
        // the endpoint can't be used to enumerate live connections.
        if (! $connection) {
            return response()->json(['message' => 'Unknown connection.'], 404);
        }

        if (! $this->sync->signatureIsValid($connection, $request->getContent(), $request->header(IntegrationSync::SIGNATURE_HEADER))) {
            IntegrationEvent::record([
                'connection_id' => $connection->id,
                'company_id' => $connection->company_id,
                'direction' => IntegrationEvent::DIRECTION_INBOUND,
                'status' => IntegrationEvent::STATUS_FAILED,
                'http_status' => 401,
                'message' => 'Signature mismatch.',
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $data = $request->validate([
            'module' => 'required|string|max:64',
            'action' => 'nullable|string|in:created,updated,deleted,upsert',
            // Accept one record or many, so a partner doesn't have to wrap a
            // single change in an array to talk to us.
            'record' => 'nullable|array',
            'records' => 'nullable|array|max:500',
        ]);

        $module = $data['module'];
        $action = $data['action'] ?? 'upsert';

        if (! IntegrationModules::isSyncable($module) || ! $connection->handles($module)) {
            IntegrationEvent::record([
                'connection_id' => $connection->id,
                'company_id' => $connection->company_id,
                'direction' => IntegrationEvent::DIRECTION_INBOUND,
                'module' => $module,
                'action' => $action,
                'status' => IntegrationEvent::STATUS_SKIPPED,
                'message' => 'Module is not enabled on this connection.',
            ]);

            return response()->json(['message' => "Module [{$module}] is not enabled on this connection."], 422);
        }

        $records = $data['records'] ?? (isset($data['record']) ? [$data['record']] : []);
        $written = $this->sync->applyRecords($connection, $module, $records, $action === 'deleted' ? 'delete' : $action);

        IntegrationEvent::record([
            'connection_id' => $connection->id,
            'company_id' => $connection->company_id,
            'direction' => IntegrationEvent::DIRECTION_INBOUND,
            'module' => $module,
            'action' => $action,
            'status' => IntegrationEvent::STATUS_OK,
            'http_status' => 200,
            'message' => "Applied {$written} of ".count($records).' record(s).',
        ]);

        return response()->json(['applied' => $written, 'received' => count($records)]);
    }
}
