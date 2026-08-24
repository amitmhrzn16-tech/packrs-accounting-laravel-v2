<?php

namespace App\Services\Ncm;

use App\Models\NcmConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Real Nepal Can Move vendor-API client.
 *
 * The NCM contract could not be verified from the build environment, so this
 * follows the same defensive shape as HttpDmsClient rather than pretending to
 * a precision we don't have:
 *
 *  - every path comes from the company's config, with NCM's documented
 *    defaults, so a corrected path is a settings change;
 *  - auth sends `Authorization: Token <key>` (NCM's documented scheme) and
 *    retries once as `Bearer` if that is rejected, so whichever the account
 *    expects, the sync works;
 *  - rows may arrive bare or wrapped in data/results/orders/records;
 *  - each field is read through a list of candidate key names, so `cod_charge`
 *    / `cod_amount` / `cod` all land in the same place.
 *
 * Short timeouts throughout: a slow NCM must not hold a PHP worker open.
 */
class HttpNcmClient implements NcmClient
{
    public function fetchOrders(NcmConfig $config, string $from, string $to): array
    {
        // One parameter pair, not six. This used to send from/to, from_date/
        // to_date and start_date/end_date together on the assumption that
        // unknown query params are ignored — NCM's API is Django REST
        // Framework, which is strict, and answered HTTP 400. The names are
        // configurable so they can be corrected from the UI without a deploy.
        $response = $this->get($config, $config->ordersPath(), [
            $config->ordersFromParam() => $from,
            $config->ordersToParam() => $to,
        ]);

        if (! $response->successful()) {
            $message = "NCM orders request failed: HTTP {$response->status()}"
                .$this->explain($response)
                ." (path {$config->ordersPath()}, params "
                ."{$config->ordersFromParam()}/{$config->ordersToParam()}).";

            // "ID parameter missing" means the configured path is a
            // single-order lookup, not a list. NCM's published client has no
            // bulk endpoint at all — orders are fetched one id at a time, or
            // pushed by webhook — so no combination of paths and date params
            // will make a range pull work. Say that, rather than leaving it
            // looking like another setting to try.
            if ($this->looksLikeSingleOrderEndpoint($response)) {
                $message .= ' This path takes a single order id, not a date range.'
                    .' NCM exposes no bulk order-list endpoint, so a range pull cannot work'
                    .' against it — orders have to be fetched per id or received by webhook.';
            }

            throw new RuntimeException($message);
        }

        $records = [];
        foreach ($this->rows($response->json() ?? []) as $row) {
            if ($record = $this->toRecord($row)) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Fetch a single order by NCM's id.
     *
     * This is the only order read NCM actually offers — /api/v1/order takes
     * ?id= and there is no list endpoint — so it backs both webhook enrichment
     * and the refresh of orders already held.
     *
     * Returns null when NCM doesn't know the id, which is a normal answer
     * rather than a failure; anything else throws so the caller can record it.
     */
    public function fetchOrder(NcmConfig $config, string $orderId): ?NcmOrderRecord
    {
        $response = $this->get($config, $config->ordersPath(), ['id' => $orderId]);

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                "NCM order lookup failed for {$orderId}: HTTP {$response->status()}"
                .$this->explain($response).'.'
            );
        }

        $body = $response->json() ?? [];

        // A detail endpoint may answer with the object itself or wrap it the
        // same way the list shape does.
        $rows = $this->rows($body);
        $row = $rows[0] ?? (is_array($body) && ! array_is_list($body) ? $body : null);

        return is_array($row) ? $this->toRecord($row, $orderId) : null;
    }

    /**
     * Map one NCM row onto the shape the rest of the sync works against.
     *
     * @param  array<string, mixed>  $row
     */
    private function toRecord(array $row, ?string $fallbackId = null): ?NcmOrderRecord
    {
        $orderId = $this->stringOrNull($this->pick($row, [
            'orderid', 'order_id', 'id', 'ncm_order_id', 'order_no', 'tracking_id',
        ])) ?? $fallbackId;

        // An order with no identifier can't be stored idempotently or
        // reconciled, so it is dropped rather than duplicated on every run.
        if ($orderId === null) {
            return null;
        }

        return new NcmOrderRecord(
            orderId: $orderId,
            vendorRef: $this->stringOrNull($this->pick($row, [
                'vendor_order_no', 'vendor_ref', 'vref', 'reference', 'order_ref', 'invoice_no',
            ])),
            customerName: $this->stringOrNull($this->pick($row, ['cname', 'customer_name', 'name', 'receiver_name'])),
            customerPhone: $this->stringOrNull($this->pick($row, ['cphone', 'customer_phone', 'phone', 'contact', 'mobile'])),
            customerAddress: $this->stringOrNull($this->pick($row, ['caddress', 'customer_address', 'address', 'destination'])),
            pickupBranch: $this->stringOrNull($this->pick($row, ['pickup_branch', 'pbranch', 'from_branch', 'creation'])),
            destinationBranch: $this->stringOrNull($this->pick($row, ['destination_branch', 'dbranch', 'to_branch', 'branch'])),
            codAmount: $this->number($this->pick($row, [
                'cod_amount', 'cod_charge', 'cod', 'collect_amount', 'payment_amount', 'amount',
            ])) ?? 0.0,
            deliveryCharge: $this->number($this->pick($row, [
                'delivery_charge', 'delivery_fee', 'shipping_charge', 'charge',
            ])) ?? 0.0,
            otherCharges: $this->number($this->pick($row, [
                'other_charges', 'service_charge', 'additional_charge', 'vat',
            ])) ?? 0.0,
            status: $this->stringOrNull($this->pick($row, [
                'last_delivery_status', 'delivery_status', 'order_status', 'status', 'state',
            ])),
            orderDate: $this->date($this->pick($row, ['added_time', 'created_at', 'order_date', 'date'])),
            deliveredAt: $this->date($this->pick($row, ['delivered_date', 'delivered_at', 'delivery_date'])),
            releasedAt: $this->date($this->pick($row, [
                'payment_date', 'released_date', 'released_at', 'settlement_date', 'paid_date',
            ])),
            raw: $row,
        );
    }

    public function testConnection(NcmConfig $config): array
    {
        try {
            $response = $this->get($config, $config->branchesPath());
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => null, 'message' => $e->getMessage(), 'sample' => null];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'status' => $response->status(),
                'message' => $response->status() === 401 || $response->status() === 403
                    ? 'NCM rejected the API token. Check the token and that it matches the selected environment.'
                    : "NCM returned HTTP {$response->status()} for {$config->branchesPath()}"
                        .$this->explain($response).'.',
                'sample' => null,
            ];
        }

        $rows = $this->rows($response->json() ?? []);

        return [
            'ok' => true,
            'status' => $response->status(),
            'message' => 'Connected to NCM. '.count($rows).' branch record(s) returned.',
            'sample' => array_slice($rows, 0, 3),
        ];
    }

    /**
     * Authenticated GET. NCM documents `Authorization: Token <key>`; if that is
     * rejected the same call is retried as `Bearer`, so an account issued a
     * bearer-style key still syncs instead of failing with a bare 401.
     */
    private function get(NcmConfig $config, string $path, array $query = []): Response
    {
        if (! $config->api_token) {
            throw new RuntimeException('NCM API token is not configured.');
        }

        $url = $config->baseUrl().$path;

        $response = $this->request($config, 'Token')->get($url, $query);

        if (in_array($response->status(), [401, 403], true)) {
            $response = $this->request($config, 'Bearer')->get($url, $query);
        }

        return $response;
    }

    /**
     * NCM's own explanation of a failure, so the message says what's actually
     * wrong instead of "check the base URL, orders path and API token" — which
     * is three guesses and no answer.
     *
     * Django REST Framework replies with {"detail": "..."} or per-field errors;
     * both are worth showing. Falls back to a snippet of the raw body, since an
     * HTML error page is itself a useful signal (usually a wrong path landing
     * on a web route rather than the API).
     */
    /** NCM answers a list-style call on a detail endpoint with an id complaint. */
    private function looksLikeSingleOrderEndpoint(Response $response): bool
    {
        return (bool) preg_match('/\bid\b[^.]{0,20}(missing|required)/i', (string) $response->body());
    }

    private function explain(Response $response): string
    {
        $body = $response->json();

        if (is_array($body)) {
            if (! empty($body['detail']) && is_string($body['detail'])) {
                return ' — '.mb_substr($body['detail'], 0, 300);
            }
            if (! empty($body['message']) && is_string($body['message'])) {
                return ' — '.mb_substr($body['message'], 0, 300);
            }

            // Field errors: {"from": ["This field is required."]}
            $parts = [];
            foreach ($body as $field => $errors) {
                if (is_string($field) && is_array($errors)) {
                    $parts[] = $field.': '.implode(' ', array_filter($errors, 'is_string'));
                }
            }
            if ($parts !== []) {
                return ' — '.mb_substr(implode('; ', $parts), 0, 300);
            }
        }

        $raw = trim(strip_tags((string) $response->body()));
        $raw = trim(preg_replace('/\s+/u', ' ', $raw));

        return $raw === '' ? '' : ' — '.mb_substr($raw, 0, 200);
    }

    private function request(NcmConfig $config, string $scheme): PendingRequest
    {
        return Http::connectTimeout(5)
            ->timeout(20)
            ->acceptJson()
            ->withHeaders(['Authorization' => $scheme.' '.$config->api_token]);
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
        foreach (['data', 'results', 'orders', 'records', 'rows', 'items', 'result'] as $key) {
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
        if ($v === null || is_array($v)) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    /** Normalises whatever date format NCM sends into Y-m-d, or null. */
    private function date(mixed $v): ?string
    {
        $s = $this->stringOrNull($v);
        if ($s === null) {
            return null;
        }

        try {
            return Carbon::parse($s)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
