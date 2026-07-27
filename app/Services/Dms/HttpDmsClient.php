<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Real DMS client. Logs in with the company's master credential and pulls the
 * date's deliveries across all clients.
 *
 * There is no published spec for the DMS and no shared contract between
 * installs, so this is deliberately forgiving rather than strict:
 *
 *  - the login and deliveries paths come from the company's config, so pointing
 *    at a different DMS is a settings change, not a code change;
 *  - auth works with a bearer token under any of the usual key names, and a DMS
 *    that only sets a session cookie is carried through by the shared jar;
 *  - rows may arrive bare or wrapped in data/deliveries/results/records/rows;
 *  - each field is read through a list of candidate key names, so `cod_amount`
 *    / `cod` / `amount` all land in the same place.
 *
 * Short timeouts throughout: a slow DMS must not hold a PHP worker open.
 */
class HttpDmsClient implements DmsClient
{
    public function fetchDeliveries(DmsSyncConfig $config, string $date): array
    {
        if (! $config->dms_base_url) {
            throw new RuntimeException('DMS base URL is not configured.');
        }

        $base = rtrim($config->dms_base_url, '/');

        // Shared jar so a cookie-session DMS stays logged in for the fetch.
        $jar = new CookieJar();
        $client = Http::connectTimeout(5)->timeout(15)->acceptJson()
            ->withOptions(['cookies' => $jar]);

        if ($token = $this->authenticate($client, $config, $base)) {
            $client = $client->withToken($token);
        }

        $response = $client->get($base.$config->fetchPath(), [
            'date' => $date,
            'from' => $date,
            'to' => $date,
            'branch' => $config->branch_id,
            'branch_id' => $config->branch_id,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                "DMS deliveries request failed: HTTP {$response->status()}. Check the records path."
            );
        }

        return collect($this->rows($response->json() ?? []))
            ->map(fn (array $r) => new DmsDeliveryRecord(
                clientName: (string) ($this->pick($r, ['client_name', 'client', 'customer_name', 'customer', 'merchant']) ?? 'Unknown'),
                clientRef: $this->stringOrNull($this->pick($r, ['client_id', 'client_ref', 'customer_id', 'merchant_id'])),
                riderName: $this->stringOrNull($this->pick($r, ['rider_name', 'rider', 'courier_name', 'courier', 'staff_name'])),
                riderRef: $this->stringOrNull($this->pick($r, ['rider_id', 'rider_ref', 'courier_id', 'staff_id'])),
                packages: (int) ($this->number($this->pick($r, ['packages', 'parcel_count', 'parcels', 'qty', 'count'])) ?? 0),
                codAmount: $this->number($this->pick($r, ['cod_amount', 'cod', 'amount', 'cod_total', 'total'])) ?? 0.0,
                date: (string) ($this->pick($r, ['date', 'delivery_date', 'dms_date']) ?? $date),
                branch: $this->stringOrNull($this->pick($r, ['branch', 'branch_name'])) ?? $config->branch_name,
                status: $this->stringOrNull($this->pick($r, ['status', 'delivery_status', 'state'])),
            ))
            ->all();
    }

    /**
     * Log in with the master username/password.
     *
     * Returns the bearer token when the DMS issues one, or null when it
     * authenticates by session cookie instead — the jar covers that case, so a
     * missing token is not an error on its own. A non-2xx response is.
     */
    private function authenticate(PendingRequest $client, DmsSyncConfig $config, string $base): ?string
    {
        $response = $client->post($base.$config->loginPath(), [
            'username' => $config->dms_username,
            'password' => $config->dms_password,
            // Some installs name the field `email`. Harmless duplication, and it
            // saves a round trip of "which key does your login take?".
            'email' => $config->dms_username,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                "DMS login failed: HTTP {$response->status()}. Check the base URL, login path and credentials."
            );
        }

        return $this->token($response->json() ?? []);
    }

    private function token(mixed $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }
        foreach (['token', 'access_token', 'accessToken', 'auth_token', 'jwt', 'api_token'] as $key) {
            if (! empty($body[$key]) && is_string($body[$key])) {
                return $body[$key];
            }
        }

        // Commonly nested one level under `data`.
        return isset($body['data']) ? $this->token($body['data']) : null;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(mixed $body): array
    {
        if (! is_array($body)) {
            return [];
        }
        if (array_is_list($body)) {
            return array_values(array_filter($body, 'is_array'));
        }
        foreach (['data', 'deliveries', 'results', 'records', 'rows', 'items'] as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                return $this->rows($body[$key]);
            }
        }

        return [];
    }

    private function pick(array $row, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                return $row[$key];
            }
        }

        return null;
    }

    /** Tolerates "1,234.50" and "Rs 1234.50". */
    private function number(mixed $v): ?float
    {
        if ($v === null) {
            return null;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $v);

        return is_numeric($clean) ? (float) $clean : null;
    }

    private function stringOrNull(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }
}
