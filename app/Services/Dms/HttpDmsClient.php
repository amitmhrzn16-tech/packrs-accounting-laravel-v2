<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * DMS client for an install that exposes a JSON API.
 *
 * Answers at three levels: the aggregate deliveries report (`fetchDeliveries`),
 * the vendor list (`fetchVendors`) and individual packages (`fetchPackages`).
 *
 * There is no published spec and no shared contract between DMS installs, so
 * this is deliberately forgiving rather than strict:
 *
 *  - every path comes from the company's config, so pointing at a different DMS
 *    is a settings change, not a code change;
 *  - auth covers all three shapes a DMS uses in the wild — see AUTH MODES;
 *  - rows may arrive bare or wrapped in data/deliveries/results/records/rows;
 *  - each field is read through a list of candidate key names, so `cod_amount`
 *    / `cod` / `codCharge` all land in the same place.
 *
 * ─── FIELD MAPPING ──────────────────────────────────────────────────────────
 * The candidate key names live in {@see self::PACKAGE_FIELDS} and
 * {@see self::VENDOR_FIELDS}. Those two constants are the ONLY place that
 * knows what the DMS calls things — when the real contract is confirmed, put
 * its exact keys first in each list. Nothing else in the file needs touching.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * ─── AUTH MODES ─────────────────────────────────────────────────────────────
 *  master            one login (or one static API key), one response covering
 *                    every vendor. No vendor argument is needed.
 *  master_per_vendor one login, but the request must name a vendor — the sync
 *                    calls this once per vendor account.
 *  vendor_key        each vendor has its own API key or login, taken from the
 *                    DmsVendorAccount rather than the company config.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Short timeouts throughout: a slow DMS must not hold a PHP worker open.
 */
class HttpDmsClient implements DmsVendorClient
{
    /** Page size for the package endpoint, and a hard stop on pagination. */
    private const PAGE_SIZE = 200;

    private const MAX_PAGES = 50;

    /**
     * Candidate key names per canonical package field, most specific first.
     * The first key present and non-empty on the row wins.
     */
    private const PACKAGE_FIELDS = [
        'package_number' => ['package_number', 'package_no', 'packageNumber', 'tracking_number', 'tracking_code', 'awb', 'code', 'id'],
        'vendor_name' => ['vendor_name', 'vendor', 'vendorName', 'client_name', 'client', 'merchant_name', 'merchant', 'customer_name_vendor'],
        'vendor_ref' => ['vendor_id', 'vendor_ref', 'vendorId', 'client_id', 'merchant_id'],
        // The shop's own order number. Its shape varies more than most, because
        // it is the vendor's identifier travelling through the courier's system.
        'order_ref' => ['order_serial_no', 'ref_id', 'order_id', 'order_no', 'reference', 'vendor_order_no', 'invoice_no', 'client_ref'],
        'customer_name' => ['customer_name', 'customer', 'receiver_name', 'receiver', 'consignee', 'name'],
        'customer_phone' => ['customer_phone', 'mobile', 'phone', 'receiver_phone', 'contact', 'contact_number'],
        'customer_address' => ['customer_address', 'address', 'delivery_address', 'receiver_address', 'destination'],
        'branch' => ['branch', 'branch_name', 'branchName', 'hub', 'station'],
        'package_type' => ['package_type', 'packageType', 'type', 'service_type', 'product_type'],
        'status' => ['status', 'delivery_status', 'package_status', 'state', 'current_status'],
        'cod_amount' => ['cod_amount', 'cod', 'codAmount', 'cod_charge', 'package_amount', 'amount', 'cod_total'],
        'delivery_charge' => ['delivery_charge', 'deliveryCharge', 'shipping_charge', 'charge', 'delivery_fee'],
        'rider_name' => ['rider_name', 'rider', 'riderName', 'courier_name', 'courier', 'staff_name', 'delivered_by'],
        'rider_ref' => ['rider_id', 'rider_ref', 'riderId', 'courier_id', 'staff_id'],
        'created_date' => ['created_date', 'created_at', 'createdDate', 'order_date', 'booking_date', 'date_created'],
        'delivery_date' => ['delivery_date', 'delivered_date', 'deliveryDate', 'delivered_at', 'completed_date'],
    ];

    /** Candidate key names per canonical vendor field. */
    private const VENDOR_FIELDS = [
        'ref' => ['vendor_id', 'id', 'vendorId', 'client_id', 'merchant_id', 'code'],
        'name' => ['vendor_name', 'name', 'vendorName', 'client_name', 'merchant_name', 'business_name', 'company_name'],
        'phone' => ['phone', 'mobile', 'contact', 'contact_number'],
        'email' => ['email', 'email_address'],
        'address' => ['address', 'location'],
        'status' => ['status', 'is_active', 'active', 'state'],
    ];

    /** Status values that mean the vendor is switched off at the DMS. */
    private const INACTIVE_STATUSES = ['0', 'false', 'inactive', 'disabled', 'suspended', 'blocked'];

    // ── Aggregate deliveries ────────────────────────────────────────────────

    /**
     * Fetch every client's delivery/COD totals for a date using the company's
     * master DMS credential.
     *
     * @return DmsDeliveryRecord[]
     */
    public function fetchDeliveries(DmsSyncConfig $config, string $date): array
    {
        $base = $this->base($config);
        $client = $this->clientFor($config, null, $base);

        $response = $client->get($base.$config->fetchPath(), [
            'date' => $date,
            'from' => $date,
            'to' => $date,
            'branch' => $config->branch_id,
            'branch_id' => $config->branch_id,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'DMS deliveries request failed: HTTP '.$response->status().' from GET '.$base.$config->fetchPath()
                    .'. Check the records path.'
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

    // ── Vendors ─────────────────────────────────────────────────────────────

    /**
     * List the vendors the master credential can see.
     *
     * @return DmsVendorRecord[]
     */
    public function fetchVendors(DmsSyncConfig $config): array
    {
        $path = $config->vendorsPath();

        // No path is a real answer, not a blank to fill with a guess: most
        // delivery systems publish no vendor list, and inventing a route for
        // them produced a 404 that read as a misconfiguration.
        if ($path === null) {
            throw new RuntimeException(
                'This connection has no vendors path, so there is no vendor list to read. '
                    .'If the DMS is the admin panel, read it with the scraping driver — that '
                    .'derives vendors from the packages it can see. If it does publish a '
                    .'vendor feed, fill its path in.'
            );
        }

        $base = $this->base($config);
        $client = $this->clientFor($config, null, $base);

        $response = $client->get($base.$path, [
            'branch_id' => $config->branch_id,
            'limit' => self::PAGE_SIZE,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'DMS vendor list failed: HTTP '.$response->status().' from GET '.$base.$path
                    .'. Check the vendors path.'
            );
        }

        $vendors = [];
        foreach ($this->rows($response->json() ?? []) as $row) {
            $ref = $this->stringOrNull($this->field($row, self::VENDOR_FIELDS['ref']));
            $name = $this->stringOrNull($this->field($row, self::VENDOR_FIELDS['name']));

            // A vendor with neither an id nor a name is not addressable, so
            // there is nothing useful to record.
            if ($ref === null && $name === null) {
                continue;
            }

            $vendors[] = new DmsVendorRecord(
                ref: $ref ?? $name,
                name: $name ?? $ref,
                phone: $this->stringOrNull($this->field($row, self::VENDOR_FIELDS['phone'])),
                email: $this->stringOrNull($this->field($row, self::VENDOR_FIELDS['email'])),
                address: $this->stringOrNull($this->field($row, self::VENDOR_FIELDS['address'])),
                isActive: $this->isActive($this->field($row, self::VENDOR_FIELDS['status'])),
                raw: $row,
            );
        }

        return $vendors;
    }

    // ── Packages ────────────────────────────────────────────────────────────

    /**
     * Every package in the date range, optionally scoped to one vendor.
     *
     * Paginates until the DMS returns a short page, with a hard stop so a
     * pagination bug can't loop forever. A DMS that ignores the page parameter
     * would otherwise return page 1 endlessly — the repeat detection below
     * catches that and stops rather than duplicating rows.
     *
     * @return DmsPackageRecord[]
     */
    public function fetchPackages(
        DmsSyncConfig $config,
        string $from,
        string $to,
        ?DmsVendorAccount $vendor = null,
    ): array {
        if ($config->fetchesPerVendor() && ! $vendor) {
            throw new RuntimeException(
                "DMS auth mode '{$config->authMode()}' needs a vendor, but none was given."
            );
        }

        $base = $this->base($config);
        $client = $this->clientFor($config, $vendor, $base);
        $path = $base.$config->packagesPath();

        $records = [];
        $seen = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $client->get($path, $this->packageQuery($config, $vendor, $from, $to, $page));

            if (! $response->successful()) {
                throw new RuntimeException(
                    'DMS packages request failed: HTTP '.$response->status()." from GET {$path}"
                        .'. Check the packages path.'
                );
            }

            $rows = $this->rows($response->json() ?? []);
            if ($rows === []) {
                break;
            }

            $new = 0;
            foreach ($rows as $row) {
                $record = $this->toPackage($row, $config, $vendor);
                if (! $record) {
                    continue;
                }
                // Package numbers are unique in the DMS, so a repeat means the
                // endpoint ignored our page parameter.
                if (isset($seen[$record->packageNumber])) {
                    continue;
                }
                $seen[$record->packageNumber] = true;
                $records[] = $record;
                $new++;
            }

            /*
             | The same rule the scraper uses: rows we read but could not
             | understand are not an empty result. The feed answered with
             | packages and none of them carried a key this recognises, which is
             | a field-mapping problem — and reporting zero would send somebody
             | looking for deliveries that were right there in the response.
             |
             | Only on the first page, and only when nothing at all was kept:
             | later pages legitimately return duplicates, which is exactly what
             | $new === 0 exists to stop on.
             */
            if ($page === 1 && $records === []) {
                $keys = array_slice(array_keys($rows[0]), 0, 12);

                throw new RuntimeException(
                    'The DMS returned '.count($rows).' package(s) but none could be read — no row '
                        .'carried a package number under any name this recognises. The keys it sent '
                        .'were: '.implode(', ', $keys).'.'
                );
            }

            if ($new === 0 || count($rows) < self::PAGE_SIZE) {
                break;
            }
        }

        return $records;
    }

    /**
     * Query for the package endpoint. Date and vendor filters are sent under
     * several key names for the same reason the field map has aliases — the
     * extra keys are ignored by a DMS that doesn't know them.
     */
    private function packageQuery(DmsSyncConfig $config, ?DmsVendorAccount $vendor, string $from, string $to, int $page): array
    {
        $query = [
            'from_date' => $from,
            'to_date' => $to,
            'from' => $from,
            'to' => $to,
            'page' => $page,
            'limit' => self::PAGE_SIZE,
            'per_page' => self::PAGE_SIZE,
            'branch_id' => $config->branch_id,
        ];

        if ($vendor) {
            $query['vendor_id'] = $vendor->dms_vendor_ref;
            $query['vendor'] = $vendor->dms_vendor_ref;
        }

        return $query;
    }

    /** @param array<string, mixed> $row */
    private function toPackage(array $row, DmsSyncConfig $config, ?DmsVendorAccount $vendor): ?DmsPackageRecord
    {
        $number = $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['package_number']));

        // Without an identifier the row can't be upserted or looked up later,
        // and would silently duplicate on every sync.
        if ($number === null) {
            return null;
        }

        return new DmsPackageRecord(
            packageNumber: $number,
            vendorName: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['vendor_name']))
                ?? $vendor?->vendor_name
                ?? 'Unknown',
            vendorRef: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['vendor_ref']))
                ?? $vendor?->dms_vendor_ref,
            orderRef: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['order_ref'])),
            customerName: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['customer_name'])),
            customerPhone: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['customer_phone'])),
            customerAddress: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['customer_address']), 1000),
            branch: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['branch'])) ?? $config->branch_name,
            packageType: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['package_type'])),
            status: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['status'])),
            codAmount: $this->number($this->field($row, self::PACKAGE_FIELDS['cod_amount'])) ?? 0.0,
            deliveryCharge: $this->number($this->field($row, self::PACKAGE_FIELDS['delivery_charge'])),
            riderName: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['rider_name'])),
            riderRef: $this->stringOrNull($this->field($row, self::PACKAGE_FIELDS['rider_ref'])),
            createdDate: $this->date($this->field($row, self::PACKAGE_FIELDS['created_date'])),
            deliveryDate: $this->date($this->field($row, self::PACKAGE_FIELDS['delivery_date'])),
            raw: $row,
        );
    }

    // ── Auth ────────────────────────────────────────────────────────────────

    /**
     * Build an authenticated HTTP client for this config, and for this vendor
     * when the mode is per-vendor.
     *
     * A static API key short-circuits the login entirely. Otherwise we log in
     * and use the bearer token if one comes back — a DMS that authenticates by
     * session cookie instead is carried by the shared jar, so a missing token
     * is not an error on its own.
     */
    private function clientFor(DmsSyncConfig $config, ?DmsVendorAccount $vendor, string $base): PendingRequest
    {
        $jar = new CookieJar;
        $client = Http::connectTimeout(5)->timeout(30)->acceptJson()
            ->withOptions(['cookies' => $jar])
            ->withHeaders(['User-Agent' => 'PackrsAccounting/1.0 (+dms-sync)']);

        [$username, $password, $apiKey] = $this->credentials($config, $vendor);

        if ($apiKey) {
            // Sent both ways: some installs read a bearer token, others a
            // dedicated header. Neither is harmed by the other being present.
            return $client->withToken($apiKey)->withHeaders(['X-API-KEY' => $apiKey]);
        }

        if (! $username) {
            throw new RuntimeException(
                $vendor
                    ? "No credential set for DMS vendor '{$vendor->vendor_name}'."
                    : 'No DMS credential is configured.'
            );
        }

        if ($token = $this->authenticate($client, $base, $config->loginPath(), $username, $password)) {
            $client = $client->withToken($token);
        }

        return $client;
    }

    /**
     * Which credential applies. The rule lives in DmsCredentials, because the
     * scraper needs the same answer and used to have its own — a worse one.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} username, password, api key
     */
    private function credentials(DmsSyncConfig $config, ?DmsVendorAccount $vendor): array
    {
        $resolved = DmsCredentials::resolve($config, $vendor);

        return [$resolved->username, $resolved->password, $resolved->apiKey];
    }

    private function authenticate(PendingRequest $client, string $base, string $loginPath, string $username, ?string $password): ?string
    {
        $response = $client->post($base.$loginPath, [
            'username' => $username,
            'password' => $password,
            // Some installs name the field `email`. Harmless duplication, and it
            // saves a round trip of "which key does your login take?".
            'email' => $username,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'DMS login failed: HTTP '.$response->status().' from POST '.$base.$loginPath
                    .'. Check the base URL, login path and credentials.'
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

    // ── Response shaping ────────────────────────────────────────────────────

    private function base(DmsSyncConfig $config): string
    {
        if (! $config->dms_base_url) {
            throw new RuntimeException('DMS base URL is not configured.');
        }

        return rtrim($config->dms_base_url, '/');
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
        foreach (['data', 'deliveries', 'packages', 'vendors', 'results', 'records', 'rows', 'items'] as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                return $this->rows($body[$key]);
            }
        }

        return [];
    }

    /**
     * First non-empty value among the candidate keys. Matching is
     * case-insensitive on the key so a camelCase response still lands, without
     * every variant needing to be listed.
     */
    private function field(array $row, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                return $row[$key];
            }
        }

        $lowered = array_change_key_case($row, CASE_LOWER);
        foreach ($keys as $key) {
            $k = strtolower($key);
            if (array_key_exists($k, $lowered) && $lowered[$k] !== null && $lowered[$k] !== '') {
                return $lowered[$k];
            }
        }

        return null;
    }

    /** Kept for the aggregate path, which uses exact keys only. */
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
        if ($v === null || is_array($v)) {
            return null;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $v);

        return is_numeric($clean) ? (float) $clean : null;
    }

    private function stringOrNull(mixed $v, int $max = 255): ?string
    {
        if ($v === null || is_array($v)) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' || $s === '-' ? null : mb_substr($s, 0, $max);
    }

    /** Accepts Y-m-d, Y/m/d and full timestamps; anything else is no date. */
    private function date(mixed $v): ?string
    {
        $s = $this->stringOrNull($v);
        if ($s === null || $s === '0000-00-00') {
            return null;
        }
        try {
            return CarbonImmutable::parse(str_replace('/', '-', $s))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Treats a missing status as active — most vendor lists only flag the off case. */
    private function isActive(mixed $v): bool
    {
        if ($v === null) {
            return true;
        }
        if (is_bool($v)) {
            return $v;
        }

        return ! in_array(strtolower(trim((string) $v)), self::INACTIVE_STATUSES, true);
    }
}
