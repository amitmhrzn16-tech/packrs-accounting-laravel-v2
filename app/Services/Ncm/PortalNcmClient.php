<?php

namespace App\Services\Ncm;

use App\Models\NcmConfig;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads historical orders out of the NCM vendor portal.
 *
 * NCM's API has no bulk order-list endpoint — /api/v1/order takes a single ?id=
 * — so the API can never answer "what happened last month". The vendor portal
 * can: it lists every order with a working date filter. This drives that portal
 * the same way a person would.
 *
 * Contract observed directly against the live portal, not guessed:
 *
 *   GET  {base}/login/                    → Django form with csrfmiddlewaretoken
 *   POST {base}/login/                    → email, password, csrfmiddlewaretoken
 *   GET  {base}/accounts/vendor/orders
 *          ?branch=&status=&from=YYYY-MM-DD&to=YYYY-MM-DD&flag=&orderType=ALL&page=N
 *
 * The filter only applies when EVERY field is present — sending from/to alone is
 * silently ignored and returns the unfiltered set, which is how a backfill
 * would quietly pull the wrong 90,000 rows. Hence the full parameter set on
 * every request, orderType pinned to ALL.
 *
 * Table columns, 0-indexed: 1 ID · 2 Ref ID · 3 Order type · 4 Created (d/m/Y)
 * 5 Branch · 6 Receiver · 7 Phone · 8 Address · 9 COD · 10 Desc · 11 Status.
 *
 * Per-order lookups and the connection test stay on the API client, which does
 * those well; this only supplies the list the API lacks.
 */
class PortalNcmClient implements NcmClient
{
    private const DEFAULT_BASE = 'https://portal.nepalcanmove.com';

    private const DEFAULT_LOGIN = '/login/';

    private const DEFAULT_ORDERS = '/accounts/vendor/orders';

    /** The portal paginates at 25; a wide range is a lot of requests. */
    private const MAX_PAGES = 400;

    public function __construct(private readonly HttpNcmClient $api) {}

    public function fetchOrders(NcmConfig $config, string $from, string $to): array
    {
        $base = rtrim($config->portal_base_url ?: self::DEFAULT_BASE, '/');
        $client = $this->login($config, $base);
        $ordersPath = '/'.ltrim($config->portal_orders_path ?: self::DEFAULT_ORDERS, '/');

        $records = [];
        $seen = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $res = $client->get($base.$ordersPath, [
                // Every field, every time — a partial set disables filtering.
                'branch' => '',
                'status' => '',
                'from' => $from,
                'to' => $to,
                'flag' => '',
                'orderType' => 'ALL',
                'page' => $page,
            ]);

            $this->assertNotBlocked($res, $base);

            if (! $res->successful()) {
                throw new RuntimeException(
                    "NCM portal orders request failed: HTTP {$res->status()} on page {$page}."
                );
            }

            $html = $res->body();

            if (str_contains($html, 'name="password"') && ! str_contains($html, '<table')) {
                throw new RuntimeException('NCM portal session was rejected — check the portal email and password.');
            }

            $rows = $this->parseRows($html);

            if ($rows === null) {
                throw new RuntimeException(
                    'Could not find the orders table in the NCM portal response — the page layout may have changed.'
                );
            }

            if ($rows === []) {
                break;
            }

            $new = 0;
            foreach ($rows as $record) {
                // The portal repeats the last page when asked past the end;
                // without this a wide range would loop to MAX_PAGES.
                if (isset($seen[$record->orderId])) {
                    continue;
                }
                $seen[$record->orderId] = true;
                $records[] = $record;
                $new++;
            }

            if ($new === 0) {
                break;
            }
        }

        return $records;
    }

    private const DEFAULT_DASHBOARD = '/accounts/vendor/';

    private const DEFAULT_PENDING = '/accounts/vendor/codPending';

    private const DEFAULT_TRANSFERS = '/accounts/vendor/codtransfer';

    /**
     * NCM's own outstanding-COD figure.
     *
     * Authoritative in a way the locally-derived number never was: it nets
     * returns and delivery charges off the COD, and excludes anything already
     * transferred. Net can be negative per order — an RTV parcel still owes its
     * delivery charge — so the total is a sum, not a sum of positives.
     *
     * Single page, no pagination: the report lists every outstanding order.
     *
     * @return array{orders:int, cod:float, returned:float, charge:float, net:float}
     */
    public function fetchPendingCod(NcmConfig $config): array
    {
        $base = rtrim($config->portal_base_url ?: self::DEFAULT_BASE, '/');

        return $this->readPendingCod($this->login($config, $base), $base);
    }

    /**
     * What NCM holds, in one sign-in and two pages: the pending COD, and the
     * COD still riding on parcels that are not delivered yet.
     *
     * The second comes off the dashboard, which has no table to read. Whatever
     * goes wrong there leaves its two figures null and nothing more: the
     * pending COD feeds the hourly sync, and an extra page must not fail it.
     *
     * @return array{pending: array{orders:int, cod:float, returned:float, charge:float, net:float}, value: ?float, undelivered: ?int}
     */
    public function fetchBalance(NcmConfig $config): array
    {
        $base = rtrim($config->portal_base_url ?: self::DEFAULT_BASE, '/');
        $client = $this->login($config, $base);

        $pending = $this->readPendingCod($client, $base);

        try {
            $res = $client->get($base.self::DEFAULT_DASHBOARD);
            $html = $res->successful() ? $res->body() : '';
        } catch (ConnectionException) {
            $html = '';
        }

        return ['pending' => $pending] + $this->undelivered($html);
    }

    /**
     * The dashboard's "Pending Value", and how many parcels it covers: those in
     * delivery and those on their way back, which is every parcel NCM still has.
     *
     * @return array{value: ?float, undelivered: ?int}
     */
    private function undelivered(string $html): array
    {
        $text = $this->pageText($html);

        $value = preg_match('/pending value[ *:]*rs\.? ?(-?[\d,]+(?:\.\d+)?)/i', $text, $m)
            ? $this->number($m[1])
            : null;

        $count = fn (string $label) => preg_match('/([\d,]+) '.$label.'\b/i', $text, $m)
            ? (int) str_replace(',', '', $m[1])
            : null;
        $out = $count('in delivery');
        $back = $count('return process');

        return [
            'value' => $value,
            'undelivered' => $out === null || $back === null ? null : $out + $back,
        ];
    }

    /** A page's words on one line. */
    private function pageText(string $html): string
    {
        $html = preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $html) ?? '';
        // A space for every tag, or two neighbouring boxes read as one number.
        $text = html_entity_decode(preg_replace('/<[^>]*>/', ' ', $html) ?? '', ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? '');
    }

    /** @return array{orders:int, cod:float, returned:float, charge:float, net:float} */
    private function readPendingCod(PendingRequest $client, string $base): array
    {
        $res = $client->get($base.self::DEFAULT_PENDING);
        $this->assertNotBlocked($res, $base);
        if (! $res->successful()) {
            throw new RuntimeException("NCM COD pending request failed: HTTP {$res->status()}.");
        }

        $table = $this->tableWithHeaders($res->body(), ['order id', 'cod', 'net']);
        if ($table === null) {
            throw new RuntimeException(
                'Could not find the COD pending table in the NCM portal response — the layout may have changed.'
            );
        }

        $totals = ['orders' => 0, 'cod' => 0.0, 'returned' => 0.0, 'charge' => 0.0, 'net' => 0.0];

        foreach ($table as $cells) {
            if (count($cells) < 5) {
                continue;
            }
            $totals['orders']++;
            $totals['cod'] += $this->number($cells[1]) ?? 0;
            $totals['returned'] += $this->number($cells[2]) ?? 0;
            $totals['charge'] += $this->number($cells[3]) ?? 0;
            $totals['net'] += $this->number($cells[4]) ?? 0;
        }

        foreach (['cod', 'returned', 'charge', 'net'] as $k) {
            $totals[$k] = round($totals[$k], 2);
        }

        return $totals;
    }

    /**
     * NCM's COD settlement batches for a date range — what it has actually paid.
     *
     * @return array<int, array{cod_id:string, transfer_date:string, orders_count:int, amount:float}>
     */
    public function fetchCodTransfers(NcmConfig $config, ?string $from = null, ?string $to = null): array
    {
        $base = rtrim($config->portal_base_url ?: self::DEFAULT_BASE, '/');
        $client = $this->login($config, $base);

        $out = [];
        $seen = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $res = $client->get($base.self::DEFAULT_TRANSFERS, array_filter([
                'from' => $from,
                'to' => $to,
                'page' => $page,
            ], fn ($v) => $v !== null && $v !== ''));

            $this->assertNotBlocked($res, $base);

            if (! $res->successful()) {
                throw new RuntimeException(
                    "NCM COD transfers request failed: HTTP {$res->status()} on page {$page}."
                );
            }

            $table = $this->tableWithHeaders($res->body(), ['cod id', 'transfer date', 'amount']);
            if ($table === null) {
                throw new RuntimeException(
                    'Could not find the COD transfers table in the NCM portal response — the layout may have changed.'
                );
            }

            $new = 0;
            foreach ($table as $cells) {
                if (count($cells) < 4) {
                    continue;
                }
                $codId = $this->clean($cells[0]);
                if ($codId === null || isset($seen[$codId])) {
                    continue;
                }
                $date = $this->date($cells[1]);
                if ($date === null) {
                    // Never skipped quietly. A date this could not read used to
                    // drop the row, and a page of dropped rows looked like the
                    // end of the list: every transfer from August 2026 on was
                    // lost that way, with nothing on screen to say so.
                    throw new RuntimeException(
                        "NCM transfer {$codId} has a date this app cannot read: \"{$cells[1]}\". "
                        .'Nothing was skipped; the date format on the NCM portal has changed.'
                    );
                }
                $seen[$codId] = true;
                $new++;
                $out[] = [
                    'cod_id' => $codId,
                    'transfer_date' => $date,
                    'orders_count' => (int) ($this->number($cells[2]) ?? 0),
                    'amount' => $this->number($cells[3]) ?? 0.0,
                ];
            }

            // The portal repeats the last page rather than 404ing.
            if ($new === 0) {
                break;
            }
        }

        return $out;
    }

    /**
     * Rows of the first table whose header row contains all the given needles.
     * The pending page leads with an unrelated invoice-header table, so taking
     * "the first table" would silently read the wrong one.
     *
     * @return array<int, array<int, string>>|null
     */
    private function tableWithHeaders(string $html, array $needles): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return null;
        }

        $xpath = new \DOMXPath($doc);

        foreach ($xpath->query('//table') as $table) {
            $headers = [];
            foreach ($xpath->query('.//thead//th', $table) as $th) {
                $headers[] = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $th->textContent)));
            }
            $joined = implode('|', $headers);

            foreach ($needles as $needle) {
                if (! str_contains($joined, $needle)) {
                    continue 2;
                }
            }

            $rows = [];
            foreach ($xpath->query('.//tbody/tr', $table) as $tr) {
                $cells = [];
                foreach ($xpath->query('./td', $tr) as $td) {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
                }
                if ($cells !== []) {
                    $rows[] = $cells;
                }
            }

            return $rows;
        }

        return null;
    }

    private const DEFAULT_EXPORT = '/accounts/vendor/codExport';

    /**
     * The per-order breakdown of one COD settlement.
     *
     * The portal offers this as both a print view and a CSV export; the CSV is
     * used because it is already structured — no PDF or HTML parsing, and the
     * columns are named rather than positional.
     *
     * Header: SN, Order ID, Customer Name, Weight, Description, Reference ID,
     * COD, Charge, Net. Order IDs arrive prefixed with '#'.
     *
     * @return array<int, array{order_id:string, reference:?string, customer_name:?string, cod:float, charge:float, net:float}>
     */
    public function fetchTransferOrders(NcmConfig $config, string $codId): array
    {
        $base = rtrim($config->portal_base_url ?: self::DEFAULT_BASE, '/');
        $client = $this->login($config, $base);

        // The row shows "COD811485"; the export is keyed on the bare number.
        $ref = ltrim(preg_replace('/[^0-9]/', '', $codId), '0') ?: $codId;

        $res = $client->get($base.self::DEFAULT_EXPORT.'/'.$ref);

        $this->assertNotBlocked($res, $base);

        if (! $res->successful()) {
            throw new RuntimeException(
                "NCM COD export failed for {$codId}: HTTP {$res->status()}."
            );
        }

        $body = trim($res->body());

        // A session lapse redirects to an HTML login page with a 200.
        if ($body === '' || preg_match('/^\s*<(!doctype|html)/i', $body)) {
            $this->sessions = [];

            throw new RuntimeException(
                "NCM COD export for {$codId} returned a page rather than CSV — the session may have lapsed."
            );
        }

        // Read as CSV, not split on line ends: a parcel description may hold a
        // line break inside its quotes, and splitting there cut that order in
        // two and lost its COD and charge.
        $records = $this->csvRecords($body);
        $header = array_map(
            fn ($h) => mb_strtolower(trim((string) $h, " \"'\u{FEFF}")),
            array_shift($records) ?? []
        );

        $col = function (string $needle) use ($header) {
            foreach ($header as $i => $name) {
                if (str_contains($name, $needle)) {
                    return $i;
                }
            }

            return null;
        };

        $iOrder = $col('order id');
        $iRef = $col('reference');
        $iName = $col('customer');
        $iCod = $col('cod');
        $iCharge = $col('charge');
        $iNet = $col('net');

        if ($iOrder === null || $iNet === null) {
            throw new RuntimeException(
                "NCM COD export for {$codId} is missing the Order ID or Net column."
            );
        }

        $rows = [];
        foreach ($records as $cells) {
            // '#23948982' -> '23948982', matching the id the order list carries.
            // The last row is NCM's own total and has no order id.
            $orderId = ltrim(trim((string) ($cells[$iOrder] ?? '')), '#');
            if ($orderId === '') {
                continue;
            }

            $rows[] = [
                'order_id' => $orderId,
                'reference' => $iRef !== null ? ($this->clean($cells[$iRef] ?? '')) : null,
                'customer_name' => $iName !== null ? ($this->clean($cells[$iName] ?? '')) : null,
                'cod' => $iCod !== null ? ($this->number($cells[$iCod] ?? '') ?? 0.0) : 0.0,
                'charge' => $iCharge !== null ? ($this->number($cells[$iCharge] ?? '') ?? 0.0) : 0.0,
                'net' => $this->number($cells[$iNet] ?? '') ?? 0.0,
            ];
        }

        return $rows;
    }

    /** @return array<int, array<int, string|null>> */
    private function csvRecords(string $body): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $body);
        rewind($stream);

        $records = [];
        while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
            if ($cells !== [null]) {
                $records[] = $cells;
            }
        }
        fclose($stream);

        return $records;
    }

    private const DEFAULT_ORDER = '/accounts/vendor/order';

    /** Every delivery status the portal's own filter offers. */
    private const DELIVERY_STATUSES = [
        'Drop off Order Created', 'Drop off Order Collected', 'Pickup Order Created', 'Order Created',
        'Sent for Pickup', 'Pickup Complete', 'Dispatched', 'Arrived', 'Returned to Warehouse',
        'Sent for Delivery', 'Delivered', 'Sent to Vendor',
    ];

    /**
     * What NCM says about one order on its own page.
     *
     * The order list cannot answer this: it leaves cancelled orders out, and it
     * lists an order under a new number ("-RTV" added) while it is being
     * returned. The order's page stays under the plain number for good, and
     * opens with whether the order is Active, Returned or Cancelled. The last
     * delivery status alone would not do: a cancelled order still says "Sent
     * for Pickup".
     *
     * @return array{state:string, status:?string}|null null when NCM has no such order
     */
    public function fetchOrderState(NcmConfig $config, string $orderId): ?array
    {
        $number = preg_replace('/-RTV$/i', '', trim($orderId));

        if (! ctype_digit($number)) {
            return null;
        }

        $base = rtrim($config->portal_base_url ?: self::DEFAULT_BASE, '/');
        $res = $this->login($config, $base)->get($base.self::DEFAULT_ORDER.'/'.$number);

        $this->assertNotBlocked($res, $base);

        if ($res->status() === 404) {
            return null;
        }

        if (! $res->successful()) {
            throw new RuntimeException("NCM order {$number} could not be read: HTTP {$res->status()}.");
        }

        $text = $this->pageText($res->body());

        // "#28360215 Cancelled Nov. 23, 2026, 6:03 p.m."
        $head = '/#'.$number.' ([A-Z][A-Za-z -]{2,30}?) [A-Z][a-z]{2,8}\.? \d{1,2}, \d{4}/';

        if (! preg_match($head, $text, $m, PREG_OFFSET_CAPTURE)) {
            // Either a lapsed session's login page or a changed layout. Both
            // mean nothing is known, which must not be taken for an answer.
            $this->sessions = [];

            throw new RuntimeException("NCM's page for order {$number} does not show its state.");
        }

        $known = implode('|', array_map(fn ($s) => preg_quote($s, '/'), self::DELIVERY_STATUSES));
        // The newest step comes first under this heading.
        $status = preg_match("/Order Status ({$known})\b/", $text, $s, 0, $m[0][1]) ? $s[1] : null;

        return ['state' => $m[1][0], 'status' => $status];
    }

    /** Per-id reads work on the API; the portal list can't answer them. */
    public function fetchOrder(NcmConfig $config, string $orderId): ?NcmOrderRecord
    {
        return $config->api_token ? $this->api->fetchOrder($config, $orderId) : null;
    }

    /**
     * Reports on whichever credentials are configured, so the button says
     * something useful whether the token, the portal login, or both are set.
     */
    public function testConnection(NcmConfig $config): array
    {
        $parts = [];
        $ok = false;

        if ($config->api_token) {
            $api = $this->api->testConnection($config);
            $ok = $api['ok'];
            $parts[] = 'API: '.$api['message'];
        }

        if (filled($config->getRawOriginal('portal_password')) && $config->portal_email) {
            try {
                $base = rtrim($config->portal_base_url ?: self::DEFAULT_BASE, '/');
                // Always a fresh sign-in: this is the test of the password.
                $this->signIn($config, $base);
                $ok = true;
                $parts[] = 'Portal: signed in, order history available.';
            } catch (\Throwable $e) {
                $parts[] = 'Portal: '.$e->getMessage();
            }
        } else {
            $parts[] = 'Portal: no credentials saved, so historical orders cannot be backfilled.';
        }

        return [
            'ok' => $ok,
            'status' => null,
            'message' => implode(' | ', $parts),
            'sample' => null,
        ];
    }

    /** @var array<string, array{client: PendingRequest, at: int}> */
    private array $sessions = [];

    /** How long one signed-in session is used before signing in again. */
    private const SESSION_SECONDS = 600;

    /**
     * A signed-in client, reused for the run.
     *
     * Reading a month of transfers is one request per statement. Signing in
     * again before each one tripled that for no gain, on a portal whose bot
     * protection is watching.
     */
    private function login(NcmConfig $config, string $base): PendingRequest
    {
        if (! $config->portal_email || ! $config->portal_password) {
            throw new RuntimeException('NCM portal credentials are not configured.');
        }

        $key = $base.'|'.$config->portal_email.'|'.sha1((string) $config->portal_password);
        $held = $this->sessions[$key] ?? null;

        if ($held !== null && time() - $held['at'] < self::SESSION_SECONDS) {
            return $held['client'];
        }

        $client = $this->signIn($config, $base);
        $this->sessions[$key] = ['client' => $client, 'at' => time()];

        return $client;
    }

    private function signIn(NcmConfig $config, string $base): PendingRequest
    {
        $loginPath = '/'.ltrim($config->portal_login_path ?: self::DEFAULT_LOGIN, '/');
        $loginUrl = $base.$loginPath;

        $jar = new CookieJar;
        $client = Http::connectTimeout(10)->timeout(60)
            ->withOptions(['cookies' => $jar])
            ->withHeaders(['User-Agent' => 'PackrsAccounting/1.0 (+ncm-backfill)']);

        $page = $client->get($loginUrl);
        $this->assertNotBlocked($page, $base);
        if (! $page->successful()) {
            throw new RuntimeException("NCM portal login page failed: HTTP {$page->status()}.");
        }

        $token = $this->csrfToken($page->body());

        // Django rejects a CSRF post without a same-origin Referer.
        $res = $client->asForm()
            ->withHeaders(['Referer' => $loginUrl])
            ->post($loginUrl, array_filter([
                'csrfmiddlewaretoken' => $token,
                'email' => $config->portal_email,
                'password' => $config->portal_password,
            ], fn ($v) => $v !== null));

        $this->assertNotBlocked($res, $base);

        if (! $res->successful()) {
            throw new RuntimeException("NCM portal login failed: HTTP {$res->status()}.");
        }

        // Django re-renders the form on bad credentials rather than erroring.
        if (str_contains($res->body(), 'name="password"')) {
            throw new RuntimeException('NCM portal login was rejected — check the email and password.');
        }

        return $client;
    }

    /**
     * NCM's host runs Imunify360, which answers an automated request with its
     * own HTML interstitial instead of the page asked for — sometimes as a 403,
     * sometimes as a 200 carrying nothing we can parse.
     *
     * Detecting it explicitly matters because every other failure in this class
     * points at a credential or a path, and a blocked IP is neither. Left
     * undetected, a block reaches the login-form check below and is reported as
     * "check the email and password", sending someone to re-type a password
     * that was never wrong. Nor is it worth retrying: the IP has to be allowed
     * by NCM before any request from this server can succeed.
     */
    private function assertNotBlocked(Response $res, string $base): void
    {
        // The interstitial is small and says so near the top; no need to scan a
        // full order page for every request.
        $head = strtolower(substr($res->body(), 0, 4000));

        $blocked = str_contains($head, 'imunify360')
            || (str_contains($head, 'access denied') && str_contains($head, 'bot'));

        if (! $blocked) {
            return;
        }

        throw new RuntimeException(
            "Blocked by bot protection (Imunify360) at {$base} — HTTP {$res->status()}. "
            .'This is not a credential, path or token problem, and retrying will not clear it: '
            ."the outbound IP of this server has to be allowed by whoever runs {$base}. "
            .'Ask NCM IT to whitelist it for automated vendor access, quoting the '
            .'"PackrsAccounting" user agent this client sends.'
        );
    }

    private function csrfToken(string $html): ?string
    {
        if (preg_match('/name=["\']csrfmiddlewaretoken["\'][^>]*value=["\']([^"\']+)["\']/i', $html, $m)
            || preg_match('/value=["\']([^"\']+)["\'][^>]*name=["\']csrfmiddlewaretoken["\']/i', $html, $m)) {
            return html_entity_decode($m[1]);
        }

        return null;
    }

    /** @return array<int, NcmOrderRecord>|null null when the table is missing */
    private function parseRows(string $html): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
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

        $cols = $this->columns($xpath, $table);
        $records = [];

        foreach ($xpath->query('.//tbody/tr', $table) as $tr) {
            $cells = [];
            foreach ($xpath->query('./td', $tr) as $td) {
                $cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
            }
            if (count($cells) < 6) {
                continue;
            }

            $cell = fn (string $f) => $cells[$cols[$f] ?? -1] ?? '';

            $orderId = $this->clean($cell('id'));
            if ($orderId === null) {
                continue;
            }

            $records[] = new NcmOrderRecord(
                orderId: $orderId,
                vendorRef: $this->clean($cell('ref')),
                customerName: $this->clean($cell('receiver')),
                customerPhone: $this->clean($cell('phone')),
                customerAddress: $this->clean($cell('address')),
                destinationBranch: $this->clean($cell('branch')),
                codAmount: $this->number($cell('cod')) ?? 0.0,
                status: $this->clean($cell('status')),
                orderDate: $this->date($cell('created')),
                raw: ['source' => 'portal'] + array_filter([
                    'order_type' => $this->clean($cell('type')),
                    'track_id' => $this->clean($cell('track')),
                ]),
            );
        }

        return $records;
    }

    /** @return array<string,int> */
    private function columns(\DOMXPath $xpath, \DOMElement $table): array
    {
        $fallback = [
            'id' => 1, 'ref' => 2, 'type' => 3, 'created' => 4, 'branch' => 5,
            'receiver' => 6, 'phone' => 7, 'address' => 8, 'cod' => 9,
            'status' => 11, 'track' => 12,
        ];
        $hints = [
            'id' => 'id', 'ref id' => 'ref', 'order' => 'type', 'created' => 'created',
            'branch' => 'branch', 'receiver' => 'receiver', 'phone' => 'phone',
            'address' => 'address', 'cod' => 'cod', 'status' => 'status', 'track' => 'track',
        ];

        $headers = [];
        foreach ($xpath->query('.//thead//th', $table) as $i => $th) {
            $headers[$i] = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $th->textContent)));
        }

        $cols = $fallback;
        foreach ($hints as $needle => $field) {
            foreach ($headers as $i => $text) {
                // Exact-ish match first so "Ref ID" doesn't claim the "ID" slot.
                if ($text === $needle) {
                    $cols[$field] = $i;

                    continue 2;
                }
            }
        }

        return $cols;
    }

    private function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        // The transfers report writes dates the way Django does by default:
        // "July 26, 2026", but "Aug. 2, 2026" and "Sept. 5, 2026", with a dot
        // on every month it shortens. PHP reads "Aug" and "Sep".
        $v = preg_replace('/^Sept\b/i', 'Sep', str_replace('.', '', $v));

        // Portal renders d/m/Y.
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y', 'F j, Y', 'M j, Y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $v);
            if ($parsed instanceof \DateTimeImmutable) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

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
}
