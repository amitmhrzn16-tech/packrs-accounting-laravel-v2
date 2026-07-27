<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * DMS client for a server-rendered admin panel.
 *
 * The DMS has no JSON API — it's a CodeIgniter admin UI. This logs in through
 * the same form a person would use and reads the Deliveries report, which is a
 * plain GET with query filters, then parses the HTML table.
 *
 * Contract observed directly against the live panel (not guessed):
 *
 *   GET  {base}/dmsadmin/login                    → form carrying csrf_test_name
 *   POST {form action, e.g. /dmsadmin/account/userLogin}
 *          username, password, csrf_test_name     → session cookie
 *   GET  {base}/dmsadmin/package/deliveries
 *          ?from_date=&to_date=&action=search&page=N&limit=M
 *
 * Deliveries table columns, 0-indexed:
 *   2 Branch · 3 Package Number · 4 Vendor Name · 5 Customer · 6 Mobile
 *   7 Address · 8 Created Date · 9 Package Amount · 10 Package Type
 *   11 Delivery Date · 12 Rider/Courier · 13 Status
 *
 * This is scraping, so it is inherently brittle: any change to that table's
 * column order breaks the mapping. Column positions are resolved from the
 * header text where possible so a re-order is survivable, falling back to the
 * indices above. A structural change to the page will surface as a failed sync
 * log rather than silently wrong numbers — parseRow bails on a short row, and
 * fetchDeliveries throws when the table can't be found at all.
 */
class ScrapingDmsClient implements DmsClient
{
    /** Deliveries page rows per request. */
    private const PAGE_SIZE = 200;

    /** Hard stop so a pagination bug can't loop forever. */
    private const MAX_PAGES = 50;

    private const DEFAULT_LOGIN_PATH = '/dmsadmin/login';
    private const DEFAULT_FETCH_PATH = '/dmsadmin/package/deliveries';

    /** Header text → canonical field, matched case-insensitively on substring. */
    private const COLUMN_HINTS = [
        'branch' => 'branch',
        'package number' => 'package_no',
        'vendor name' => 'vendor',
        'created date' => 'created_date',
        'package amount' => 'amount',
        'delivery date' => 'delivery_date',
        'rider/courier' => 'rider',
        'status' => 'status',
    ];

    /** Fallback positions, used when a header can't be matched. */
    private const COLUMN_FALLBACK = [
        'branch' => 2, 'package_no' => 3, 'vendor' => 4, 'created_date' => 8,
        'amount' => 9, 'delivery_date' => 11, 'rider' => 12, 'status' => 13,
    ];

    public function fetchDeliveries(DmsSyncConfig $config, string $date): array
    {
        if (! $config->dms_base_url) {
            throw new RuntimeException('DMS base URL is not configured.');
        }

        $base = rtrim($config->dms_base_url, '/');
        $client = $this->login($config, $base);

        $fetchPath = $this->path($config->dms_fetch_path, self::DEFAULT_FETCH_PATH);

        $records = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $res = $client->get($base.$fetchPath, [
                'from_date' => $date,
                'to_date' => $date,
                'action' => 'search',
                'page' => $page,
                'limit' => self::PAGE_SIZE,
            ]);

            if (! $res->successful()) {
                throw new RuntimeException(
                    "DMS deliveries request failed: HTTP {$res->status()}. Check the deliveries path."
                );
            }

            $html = $res->body();

            // Being bounced back to the login form means the session didn't
            // take — surface that rather than reporting zero deliveries.
            if (str_contains($html, 'name="password"') && ! str_contains($html, '<table')) {
                throw new RuntimeException('DMS session was rejected — check the credentials.');
            }

            $rows = $this->parseTable($html, $date, $config);
            if ($rows === null) {
                throw new RuntimeException(
                    'Could not find the deliveries table in the DMS response — the page layout may have changed.'
                );
            }

            $records = array_merge($records, $rows['records']);

            // Last page: the DMS returned fewer rows than we asked for.
            if ($rows['rowCount'] < self::PAGE_SIZE) {
                break;
            }
        }

        return $records;
    }

    /**
     * Fetch the login page, take its form action and CSRF token, and post the
     * credentials. Reading the action off the form rather than hardcoding it
     * means a moved login endpoint doesn't break the sync.
     */
    private function login(DmsSyncConfig $config, string $base): PendingRequest
    {
        $jar = new CookieJar();
        $client = Http::connectTimeout(10)->timeout(60)
            ->withOptions(['cookies' => $jar])
            ->withHeaders(['User-Agent' => 'PackrsAccounting/1.0 (+dms-sync)']);

        $loginPath = $this->path($config->dms_login_path, self::DEFAULT_LOGIN_PATH);
        $page = $client->get($base.$loginPath);

        if (! $page->successful()) {
            throw new RuntimeException(
                "DMS login page failed: HTTP {$page->status()}. Check the base URL and login path."
            );
        }

        $html = $page->body();
        $action = $this->loginAction($html, $base, $loginPath);
        $payload = ['username' => $config->dms_username, 'password' => $config->dms_password];

        if ($token = $this->csrfToken($html)) {
            $payload['csrf_test_name'] = $token;
        }

        $res = $client->asForm()->post($action, $payload);

        if (! $res->successful()) {
            throw new RuntimeException(
                "DMS login failed: HTTP {$res->status()}. Check the credentials."
            );
        }

        // CodeIgniter re-renders the login form on a bad password rather than
        // returning an error status, so a password field in the response is
        // the real failure signal.
        if (str_contains($res->body(), 'name="password"')) {
            throw new RuntimeException('DMS login was rejected — check the username and password.');
        }

        return $client;
    }

    private function loginAction(string $html, string $base, string $loginPath): string
    {
        if (preg_match('/<form[^>]*action=["\']([^"\']+)["\'][^>]*>(?=.*?name=["\']password["\'])/is', $html, $m)
            || preg_match('/<form[^>]*action=["\']([^"\']+)["\']/i', $html, $m)) {
            $action = html_entity_decode($m[1]);
            if (str_starts_with($action, 'http')) {
                return $action;
            }

            return $base.'/'.ltrim($action, '/');
        }

        return $base.$loginPath;
    }

    private function csrfToken(string $html): ?string
    {
        if (preg_match('/name=["\']csrf_test_name["\'][^>]*value=["\']([^"\']+)["\']/i', $html, $m)
            || preg_match('/value=["\']([^"\']+)["\'][^>]*name=["\']csrf_test_name["\']/i', $html, $m)) {
            return html_entity_decode($m[1]);
        }

        return null;
    }

    /**
     * @return array{records: array<int, DmsDeliveryRecord>, rowCount: int}|null
     */
    private function parseTable(string $html, string $date, DmsSyncConfig $config): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return null;
        }

        $xpath = new \DOMXPath($doc);
        $table = $xpath->query('//table')->item(0);
        if (! $table instanceof \DOMElement) {
            return null;
        }

        $cols = $this->resolveColumns($xpath, $table);

        $records = [];
        $rowCount = 0;

        foreach ($xpath->query('.//tbody/tr', $table) as $tr) {
            $cells = [];
            foreach ($xpath->query('./td', $tr) as $td) {
                $cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
            }
            if (count($cells) < 5) {
                continue; // "no records" placeholder row
            }
            $rowCount++;

            if ($record = $this->toRecord($cells, $cols, $date, $config)) {
                $records[] = $record;
            }
        }

        return ['records' => $records, 'rowCount' => $rowCount];
    }

    /** @return array<string, int> */
    private function resolveColumns(\DOMXPath $xpath, \DOMElement $table): array
    {
        $cols = self::COLUMN_FALLBACK;

        $headers = [];
        foreach ($xpath->query('.//thead//th', $table) as $i => $th) {
            $headers[$i] = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $th->textContent)));
        }

        foreach (self::COLUMN_HINTS as $needle => $field) {
            foreach ($headers as $i => $text) {
                if ($text !== '' && str_contains($text, $needle)) {
                    $cols[$field] = $i;
                    break;
                }
            }
        }

        return $cols;
    }

    /** @param array<int, string> $cells */
    private function toRecord(array $cells, array $cols, string $date, DmsSyncConfig $config): ?DmsDeliveryRecord
    {
        $cell = fn (string $field) => $cells[$cols[$field] ?? -1] ?? '';

        $amount = $this->number($cell('amount'));
        if ($amount === null) {
            return null;
        }

        // A delivery date is the structural signal that the package was
        // actually delivered and its COD collected. Undelivered rows (no date,
        // e.g. "Ready to Dispatch") carry an amount too, and counting those
        // would inflate the rider's expected collection.
        $deliveryDate = $this->date($cell('delivery_date'));
        if ($deliveryDate === null) {
            return null;
        }

        $rider = $this->clean($cell('rider'));
        $vendor = $this->clean($cell('vendor')) ?? 'Unknown';

        return new DmsDeliveryRecord(
            clientName: $vendor,
            clientRef: $this->clean($cell('package_no')),
            riderName: $rider,
            riderRef: null,
            packages: 1,
            codAmount: $amount,
            date: $deliveryDate,
            branch: $this->clean($cell('branch')) ?? $config->branch_name,
            status: $this->clean($cell('status')),
        );
    }

    /** The panel renders dates as Y/m/d; accept the usual separators. */
    private function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '' || $v === '-') {
            return null;
        }
        try {
            return \Carbon\CarbonImmutable::parse(str_replace('/', '-', $v))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Tolerates "1,234.50" and "Rs 1234". */
    private function number(string $v): ?float
    {
        $clean = preg_replace('/[^0-9.\-]/', '', $v);

        return is_numeric($clean) ? (float) $clean : null;
    }

    private function clean(string $v): ?string
    {
        $v = trim($v);

        return $v === '' || $v === '-' ? null : mb_substr($v, 0, 255);
    }

    private function path(?string $configured, string $default): string
    {
        $p = trim((string) $configured);

        return '/'.ltrim($p !== '' ? $p : $default, '/');
    }
}
