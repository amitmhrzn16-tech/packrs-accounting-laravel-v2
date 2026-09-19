<?php

namespace App\Services\Integrations;

use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Support\IntegrationModules;
use App\Support\OutboundUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Moves records between a company and one connected system.
 *
 * Three directions, one connection:
 *  - push   — a record changed here, POST it to them
 *  - inbound— they POSTed to our webhook, write it here
 *  - pull   — GET their list on a schedule and write it here
 *
 * Every path is best-effort and logged. A partner being down must never turn
 * into a failed save for the person entering an expense, so push swallows
 * transport errors and records them instead of throwing.
 */
class IntegrationSync
{
    public const SIGNATURE_HEADER = 'X-Packrs-Signature';

    public const TIMEOUT_SECONDS = 10;

    /**
     * Send one record change to every connection that carries its module.
     */
    public function push(Model $record, string $action): void
    {
        $module = IntegrationModules::forModel($record);
        if ($module === null) {
            return;
        }

        $companyId = $record->company_id ?? null;
        if ($companyId === null) {
            return;
        }

        $connections = IntegrationConnection::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->where('push_enabled', true)
            ->get()
            ->filter(fn (IntegrationConnection $c) => $c->handles($module));

        foreach ($connections as $connection) {
            // The change we are about to announce is the change they just sent
            // us. Announcing it back is how a sync loop starts.
            if (IntegrationContext::isApplyingFor($connection->id)) {
                continue;
            }

            $this->pushTo($connection, $module, $record, $action);
        }
    }

    private function pushTo(IntegrationConnection $connection, string $module, Model $record, string $action): void
    {
        $url = $connection->urlFor($module);
        if ($url === null) {
            IntegrationEvent::record([
                'connection_id' => $connection->id,
                'company_id' => $connection->company_id,
                'direction' => IntegrationEvent::DIRECTION_PUSH,
                'module' => $module,
                'action' => $action,
                'record_id' => (string) $record->getKey(),
                'status' => IntegrationEvent::STATUS_SKIPPED,
                'message' => 'No target URL configured on this connection.',
            ]);

            return;
        }

        if ($reason = OutboundUrl::reasonItIsUnsafe($url)) {
            IntegrationEvent::record([
                'connection_id' => $connection->id,
                'company_id' => $connection->company_id,
                'direction' => IntegrationEvent::DIRECTION_PUSH,
                'module' => $module,
                'action' => $action,
                'record_id' => (string) $record->getKey(),
                'status' => IntegrationEvent::STATUS_SKIPPED,
                'message' => 'Target URL refused: '.$reason,
            ]);

            return;
        }

        $body = [
            'module' => $module,
            'action' => $action,
            'record' => IntegrationModules::serialize($record, $module),
        ];

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders($this->signatureHeaders($connection, $body))
                ->post($url, $body);

            IntegrationEvent::record([
                'connection_id' => $connection->id,
                'company_id' => $connection->company_id,
                'direction' => IntegrationEvent::DIRECTION_PUSH,
                'module' => $module,
                'action' => $action,
                'record_id' => (string) $record->getKey(),
                'status' => $response->successful() ? IntegrationEvent::STATUS_OK : IntegrationEvent::STATUS_FAILED,
                'http_status' => $response->status(),
                'message' => $response->successful() ? null : $response->body(),
            ]);

            if ($response->successful()) {
                $connection->forceFill(['last_push_at' => now()])->saveQuietly();
            }
        } catch (ConnectionException $e) {
            IntegrationEvent::record([
                'connection_id' => $connection->id,
                'company_id' => $connection->company_id,
                'direction' => IntegrationEvent::DIRECTION_PUSH,
                'module' => $module,
                'action' => $action,
                'record_id' => (string) $record->getKey(),
                'status' => IntegrationEvent::STATUS_FAILED,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fetch each enabled module from the partner and write what comes back.
     *
     * @return array{pulled: int, failed: int}
     */
    public function pull(IntegrationConnection $connection): array
    {
        $pulled = 0;
        $failed = 0;

        foreach ($connection->syncableModules() as $module) {
            $url = $connection->urlFor($module);
            if ($url === null) {
                continue;
            }

            if ($reason = OutboundUrl::reasonItIsUnsafe($url)) {
                $failed++;
                IntegrationEvent::record([
                    'connection_id' => $connection->id,
                    'company_id' => $connection->company_id,
                    'direction' => IntegrationEvent::DIRECTION_PULL,
                    'module' => $module,
                    'status' => IntegrationEvent::STATUS_SKIPPED,
                    'message' => 'Source URL refused: '.$reason,
                ]);

                continue;
            }

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withHeaders($this->signatureHeaders($connection, []))
                    ->acceptJson()
                    ->get($url);

                if (! $response->successful()) {
                    $failed++;
                    IntegrationEvent::record([
                        'connection_id' => $connection->id,
                        'company_id' => $connection->company_id,
                        'direction' => IntegrationEvent::DIRECTION_PULL,
                        'module' => $module,
                        'status' => IntegrationEvent::STATUS_FAILED,
                        'http_status' => $response->status(),
                        'message' => $response->body(),
                    ]);

                    continue;
                }

                // Accept either a bare list or the {data: []} envelope Laravel
                // pagination produces, since the partner may well be us.
                $json = $response->json();
                $records = is_array($json['data'] ?? null) ? $json['data'] : (is_array($json) ? $json : []);

                $written = $this->applyRecords($connection, $module, $records, 'upsert');
                $pulled += $written;

                IntegrationEvent::record([
                    'connection_id' => $connection->id,
                    'company_id' => $connection->company_id,
                    'direction' => IntegrationEvent::DIRECTION_PULL,
                    'module' => $module,
                    'status' => IntegrationEvent::STATUS_OK,
                    'http_status' => $response->status(),
                    'message' => "Applied {$written} record(s).",
                ]);
            } catch (ConnectionException $e) {
                $failed++;
                IntegrationEvent::record([
                    'connection_id' => $connection->id,
                    'company_id' => $connection->company_id,
                    'direction' => IntegrationEvent::DIRECTION_PULL,
                    'module' => $module,
                    'status' => IntegrationEvent::STATUS_FAILED,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $connection->forceFill(['last_pull_at' => now()])->saveQuietly();

        return ['pulled' => $pulled, 'failed' => $failed];
    }

    /**
     * Write records the partner sent us.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return int number of records written
     */
    public function applyRecords(IntegrationConnection $connection, string $module, array $records, string $action): int
    {
        $definition = IntegrationModules::definition($module);
        if ($definition === null || ! $connection->handles($module)) {
            return 0;
        }

        $modelClass = $definition['model'];
        $matchOn = $definition['match_on'];
        $written = 0;

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            $key = $record[$matchOn] ?? null;
            if ($key === null || $key === '') {
                // Nothing to match on means we would create a duplicate on
                // every single sync. Skipping is the conservative read.
                continue;
            }

            $attributes = [];
            foreach ($definition['fields'] as $field) {
                if (array_key_exists($field, $record)) {
                    $attributes[$field] = $record[$field];
                }
            }

            if ($attributes === []) {
                continue;
            }

            IntegrationContext::applying($connection->id, function () use (
                $modelClass, $connection, $matchOn, $key, $attributes, $action, $definition, &$written
            ) {
                $existing = $modelClass::query()
                    ->where('company_id', $connection->company_id)
                    ->where($matchOn, $key)
                    ->first();

                if ($action === 'delete') {
                    // Soft-delete where the model supports it; a partner
                    // removing its copy must not vaporise our history.
                    $existing?->delete();
                    $written++;

                    return;
                }

                if ($existing) {
                    $existing->fill($attributes)->save();
                } else {
                    $attributes += [
                        'company_id' => $connection->company_id,
                        $matchOn => $key,
                    ];

                    // A sync has no acting user, but some tables insist on one.
                    if ($ownerColumn = ($definition['created_by_column'] ?? null)) {
                        $attributes[$ownerColumn] = $connection->company?->created_by_id;
                    }

                    $modelClass::create($attributes);
                }

                $written++;
            });
        }

        return $written;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, string>
     */
    public function signatureHeaders(IntegrationConnection $connection, array $body): array
    {
        $secret = (string) ($connection->signing_secret ?? '');
        if ($secret === '') {
            return [];
        }

        return [
            self::SIGNATURE_HEADER => hash_hmac('sha256', json_encode($body), $secret),
        ];
    }

    /**
     * Constant-time check of an inbound request's signature.
     *
     * A connection with no signing secret accepts unsigned calls — the URL
     * secret is then the only credential. That is a deliberate escape hatch for
     * partners that can't sign, and the UI says so.
     */
    public function signatureIsValid(IntegrationConnection $connection, string $rawBody, ?string $provided): bool
    {
        $secret = (string) ($connection->signing_secret ?? '');
        if ($secret === '') {
            return true;
        }

        if ($provided === null || $provided === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $provided);
    }
}
