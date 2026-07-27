<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Real DMS client. Logs in with the company's master credential and pulls the
 * date's deliveries across all clients.
 *
 * ⚠️ ENDPOINTS + FIELD MAPPING ARE PLACEHOLDERS. The DMS exposes a client API
 * whose exact login route, deliveries route, and JSON field names still need to
 * be confirmed. Everything DMS-specific is isolated to the two methods below —
 * `authenticate()` and the mapping in `fetchDeliveries()` — so wiring the real
 * API is a localised change, and nothing downstream needs to move.
 */
class HttpDmsClient implements DmsClient
{
    public function fetchDeliveries(DmsSyncConfig $config, string $date): array
    {
        if (! $config->dms_base_url) {
            throw new RuntimeException('DMS base URL is not configured.');
        }

        $token = $this->authenticate($config);

        // TODO(dms-spec): confirm the real deliveries endpoint + query params.
        $response = Http::withToken($token)
            ->connectTimeout(5)
            ->timeout(15)
            ->acceptJson()
            ->get(rtrim($config->dms_base_url, '/') . '/api/deliveries', [
                'date' => $date,
                'branch' => $config->branch_id,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException("DMS deliveries request failed: HTTP {$response->status()}");
        }

        // TODO(dms-spec): map the real JSON field names to DmsDeliveryRecord.
        $rows = $response->json('data') ?? $response->json() ?? [];

        return collect($rows)->map(fn (array $r) => new DmsDeliveryRecord(
            clientName: (string) ($r['client_name'] ?? $r['client'] ?? 'Unknown'),
            clientRef: isset($r['client_id']) ? (string) $r['client_id'] : null,
            riderName: $r['rider_name'] ?? $r['rider'] ?? null,
            riderRef: isset($r['rider_id']) ? (string) $r['rider_id'] : null,
            packages: (int) ($r['packages'] ?? $r['parcel_count'] ?? 0),
            codAmount: (float) ($r['cod_amount'] ?? $r['cod'] ?? 0),
            date: (string) ($r['date'] ?? $date),
            branch: $r['branch'] ?? $config->branch_name,
            status: $r['status'] ?? null,
        ))->all();
    }

    /**
     * Log in with the master username/password and return an auth token.
     *
     * TODO(dms-spec): replace with the DMS's real login contract (endpoint,
     * request body, and the response field that holds the token). If the DMS
     * uses HTTP Basic instead, swap this for Http::withBasicAuth(...) at the
     * call site.
     */
    private function authenticate(DmsSyncConfig $config): string
    {
        $response = Http::connectTimeout(5)->timeout(10)->acceptJson()->post(
            rtrim($config->dms_base_url, '/') . '/api/login',
            ['username' => $config->dms_username, 'password' => $config->dms_password],
        );

        if (! $response->successful()) {
            throw new RuntimeException("DMS login failed: HTTP {$response->status()}");
        }

        $token = $response->json('token') ?? $response->json('access_token');
        if (! $token) {
            throw new RuntimeException('DMS login succeeded but no token was returned.');
        }

        return (string) $token;
    }
}
