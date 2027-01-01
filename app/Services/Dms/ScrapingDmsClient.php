<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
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
 * The table is parsed once into {@see DmsPackageRecord}s — the full per-package
 * detail, including the customer and address columns the aggregate shape has no
 * room for. `fetchDeliveries` then derives its rows from those, so there is a
 * single parse to keep correct rather than two that can drift apart.
 *
 * This is scraping, so it is inherently brittle: any change to that table's
 * column order breaks the mapping. Column positions are resolved from the
 * header text where possible so a re-order is survivable, falling back to the
 * indices above. A structural change to the page will surface as a failed sync
 * log rather than silently wrong numbers — parsing bails on a short row, and
 * the fetch throws when the table can't be found at all.
 */
class ScrapingDmsClient implements DmsRiderAssignmentClient, DmsRiderDayClient, DmsRiderOpenParcelsClient, DmsVendorClient
{
    /** Deliveries page rows per request. */
    /**
     * Rows per request.
     *
     * The panel's own `limit` select offers 20 to 100 and stops there. Asking
     * for 200 was reading a number off nothing: a request that comes back full
     * never satisfies "fewer rows than we asked for", so the loop pages on past
     * the end of the results every time the report is busy.
     */
    private const PAGE_SIZE = 100;

    private const LARGE_PAGE_TIMEOUT_SECONDS = 180;

    /** Hard stop so a pagination bug can't loop forever. */
    private const MAX_PAGES = 50;

    /**
     * Wall-clock budget for one scrape, and why there is one at all.
     *
     * MAX_PAGES bounds the number of requests, not the time they take. Three
     * searches of up to 50 pages each, every page allowed 60 seconds to answer,
     * is a fetch that may legitimately run for hours — and vendor discovery
     * looks back thirty days through the same loop. Nothing here was watching
     * the clock, so the web server watched it instead: the request was killed
     * mid-page, and because the kill happens outside PHP the `catch` in
     * DmsSyncService never ran. The log row stayed `running` for ever, with no
     * reason on it, which is "unable to sync" with nothing to go on.
     *
     * So the scrape now ends itself before the server can, and fails the way
     * every other fault here fails: an exception with a reason, recorded on the
     * log. 0 means "work it out from PHP's own limit", which is the right
     * answer in both places this runs — a web request capped at 30 seconds
     * stops at 20 and says so, while the scheduled sync on the CLI has no cap
     * and gets the default below.
     */
    private const DEFAULT_BUDGET_SECONDS = 240;

    /** Left for the catch, the log write and the response. */
    private const BUDGET_HEADROOM_SECONDS = 10;

    /** Below this there is no point starting; page one alone may take longer. */
    private const MIN_BUDGET_SECONDS = 15;

    /** How far back fetchVendors looks when deriving the vendor list. */
    private const VENDOR_LOOKBACK_DAYS = 30;

    private const DEFAULT_LOGIN_PATH = '/dmsadmin/login';

    private const DEFAULT_FETCH_PATH = '/dmsadmin/package/deliveries';

    /**
     * All Packages — the report the sync actually needs.
     *
     * Deliveries lists what has been delivered and nothing else, so a parcel
     * still carrying uncollected COD is invisible on it. All Packages is the
     * same rows plus the ones still moving, and it is the only one that filters
     * by vendor, which a vendor-side connection needs to see just its own.
     *
     * Field names read off the panel's own search form, not guessed.
     */
    private const DEFAULT_PACKAGES_PATH = '/dmsadmin/package';

    /** payment_status: 1 is Already Paid, 2 is Cash On Delivery. */
    private const PAYMENT_STATUS_COD = '2';

    private const PAYMENT_STATUS_PAID = '1';

    /** package_status: the money is collected and owed onward. */
    private const STATUS_DELIVERED = '101';

    /**
     * package_status: still in flight, in the panel's two families.
     *
     * Asked together they do not narrow, they widen. Verified against the live
     * panel: `8` alone returns In Transit, `103` alone returns Call Not
     * Received, and `8,103` returns both — plus Cancelled and Delivered, which
     * nobody asked for. Codes below 100 describe where a parcel has got to and
     * codes above it describe how it ended, and the panel appears to hold them
     * in different columns; naming both makes its filter fall open.
     *
     * A leak here is not cosmetic. Delivered and Cancelled arriving in the
     * pending bucket books settled and abandoned parcels as money still in
     * flight, which is a vendor's COD position overstated by exactly the
     * parcels that will never pay it.
     *
     * So they are asked for separately. Ready to Pick, Pick Up, Receive,
     * Warehouse, Ready to Deliver, In Transit — then Call Not Received and
     * Postponed. Deliberately not Picked, Verified or Invoiced, and none of the
     * return states: a returned parcel collects nothing and is not pending, it
     * is finished.
     */
    private const STATUS_PENDING_MOVEMENT = ['1', '2', '4', '5', '6', '8'];

    private const STATUS_PENDING_OUTCOME = ['103', '104'];

    /**
     * What each search is allowed to bring back, by the panel's own words.
     *
     * The filter is checked rather than trusted. It falls open when the two
     * families are mixed, and it may do so again for a reason nobody has found
     * yet — a status the sync did not ask for has no business being counted,
     * whatever the query said.
     */
    private const BUCKET_STATUSES = [
        self::STATUS_DELIVERED_BUCKET => ['delivered'],
        self::STATUS_DELIVERED_DAY_BUCKET => ['delivered', 'verified', 'invoiced'],
        self::STATUS_PENDING_BUCKET => [
            'ready to pick', 'pick up', 'receive', 'warehouse',
            'ready to deliver', 'in transit',
        ],
        self::STATUS_OUTCOME_BUCKET => ['call not received', 'postponed'],
    ];

    /** Which search a query is for. */
    private const STATUS_DELIVERED_BUCKET = 'delivered';

    /**
     * Delivered on one particular day, whatever the office has done since.
     *
     * A parcel reads Delivered only until the office verifies it, then
     * Verified, then Invoiced. Its COD was collected all the same, so asking
     * one day for Delivered alone comes back short: by a tenth on the night
     * itself, and by more than half two days later (20 Dec 2026: 149
     * Delivered, 70 Verified, 115 Invoiced). The three cannot be asked for
     * together, because a code under 100 beside one over it makes the panel's
     * filter fall open, so the day is asked for with no status at all and each
     * row's own word decides.
     *
     * One day only. Over the rolling window `dms:refresh-open` reads, it would
     * bring back every parcel of the month, which that refresh does not need.
     */
    private const STATUS_DELIVERED_DAY_BUCKET = 'delivered that day';

    private const STATUS_PENDING_BUCKET = 'pending';

    private const STATUS_OUTCOME_BUCKET = 'outcome';

    /** Header text → canonical field, matched case-insensitively on substring. */
    private const COLUMN_HINTS = [
        'branch' => 'branch',
        // Deliveries calls it Package Number; All Packages calls it Package ID.
        'package number' => 'package_no',
        'package id' => 'package_no',
        'vendor name' => 'vendor',
        'customer' => 'customer',
        'mobile' => 'mobile',
        'address' => 'address',
        'created date' => 'created_date',
        'package amount' => 'amount',
        'package type' => 'package_type',
        'delivery date' => 'delivery_date',
        'rider/courier' => 'rider',
        'status' => 'status',
    ];

    private const DEFAULT_COD_REPORT_PATH = '/dmsadmin/reports/cod-report';

    /** Fallback positions, used when a header can't be matched. */
    private const COLUMN_FALLBACK = [
        'branch' => 2, 'package_no' => 3, 'vendor' => 4, 'customer' => 5,
        'mobile' => 6, 'address' => 7, 'created_date' => 8, 'amount' => 9,
        'package_type' => 10, 'delivery_date' => 11, 'rider' => 12, 'status' => 13,
    ];

    // ── Public contract ─────────────────────────────────────────────────────

    /**
     * A date's delivered packages, in the aggregate shape.
     *
     * One record per delivered package (count 1) rather than a true
     * per-vendor rollup: DmsSyncService sums them itself, and keeping the
     * package number in `clientRef` means a reconciliation discrepancy can
     * still be traced back to a specific package.
     *
     * @return DmsDeliveryRecord[]
     */
    public function fetchDeliveries(DmsSyncConfig $config, string $date): array
    {
        $records = [];

        foreach ($this->fetchPackages($config, $date, $date) as $package) {
            // A delivery date is the structural signal that the package was
            // actually delivered and its COD collected. Undelivered rows (no
            // date, e.g. "Ready to Dispatch") carry an amount too, and counting
            // those would inflate the rider's expected collection.
            if (! $package->isDelivered()) {
                continue;
            }

            // An unparseable amount is not the same as zero COD, so it is left
            // out of the reconciliation rather than counted as nothing.
            if (($package->raw['amount_raw'] ?? null) === null) {
                continue;
            }

            $records[] = new DmsDeliveryRecord(
                clientName: $package->vendorName,
                clientRef: $package->packageNumber,
                riderName: $package->riderName,
                riderRef: null,
                packages: 1,
                codAmount: $package->codAmount,
                date: $package->deliveryDate,
                branch: $package->branch,
                status: $package->status,
            );
        }

        return $records;
    }

    /**
     * Every package on the Deliveries report in the range, delivered or not.
     *
     * The panel has no vendor filter on this report, so a $vendor argument
     * filters client-side on the vendor name. That still costs a full fetch —
     * the scraping driver can't do better, which is one reason a real API is
     * worth having.
     *
     * @return DmsPackageRecord[]
     */
    /**
     * What the last fetch asked of the panel, and what came back.
     *
     * Deliberately kept on the client and read only by the connection test.
     * Three rounds have now gone: the probe reports rows for a query, the fetch
     * reports none for what should be the same query, and nobody can see both
     * side by side to say where they differ. This is that pair of numbers, and
     * it costs nothing when nobody asks for it.
     *
     * @var list<array{bucket: string, query: array<string, mixed>, rows: int, kept: int}>
     */
    public array $lastSearches = [];

    /** The vendor ids this session's panel offers; null until looked up. */
    private ?array $knownVendorIds = null;

    /** When the current scrape must stop; null outside one. */
    private ?float $deadline = null;

    /** Everything on its way, and every way of not getting there. Two families: see STATUS_PENDING_MOVEMENT. */
    private const OPEN_FOR_VENDORS = [['1', '2', '3', '4', '5', '6', '7', '8'], ['103', '104', '111']];

    private const OPEN_WORDS = [
        'ready to pick', 'pick up', 'picked', 'receive', 'warehouse', 'ready to deliver', 'ready to dispatch', 'in transit',
        'call not received', 'postponed', 'location change',
    ];

    /**
     * What the vendors' evening count needs, prepaid parcels included, which
     * fetchPackages leaves out because they are no COD:
     *
     *   created    entered in the DMS on these days
     *   delivered  with a delivery date on one of them: what the riders brought
     *   verified   outside the valley, changed on these days and now Verified or
     *              Invoiced. NCM's deliveries arrive this way, with no delivery
     *              date, so the search above never finds them.
     *   open       made since $openSince and not finished yet
     *
     * One request at a time. A parcel missing from "open" has moved on, so this
     * gives up rather than answer with half of it.
     *
     * @return array{created: DmsPackageRecord[], delivered: DmsPackageRecord[], verified: DmsPackageRecord[], open: DmsPackageRecord[]}
     */
    public function fetchForVendors(DmsSyncConfig $config, string $from, string $to, string $openSince): array
    {
        $budget = (int) config('services.dms.vendor_count_budget_seconds', 1500);
        $this->deadline = microtime(true) + (PHP_SAPI === 'cli' ? $budget : $this->budgetSeconds());

        $base = rtrim((string) $config->dms_base_url, '/');
        $client = $this->login($config, $base, $this->credentialFallback($config));
        $read = function (string $by, string $from, string $to, array $more = []) use ($client, $base, $config): array {
            $dropped = [];
            $rows = 0;
            $found = $this->search($client, $base.$this->packagesPath($config), $config, $more + [
                'action' => 'search', 'match_with' => $by, 'from_date' => $from, 'to_date' => $to,
            ], null, null, $dropped, $rows);
            if ($rows >= self::MAX_PAGES * self::PAGE_SIZE) {
                throw new RuntimeException('The DMS has more parcels than can be read at once.');
            }

            return $found;
        };
        // The panel's status filter falls open now and then, so each row's own word decides.
        $only = fn (array $rows, array $words) => array_values(array_filter($rows, fn (DmsPackageRecord $p) => in_array($p->statusLabel(), $words, true)));

        $answer = ['created' => $read('created', $from, $to), 'delivered' => [], 'open' => []];
        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            array_push($answer['delivered'], ...$read('delivery_date_time', $day->toDateString(), $day->toDateString()));
        }
        $answer['verified'] = $only($read('modified', $from, $to, ['package_type' => '2', 'package_status' => ['9', '10']]), ['verified', 'invoiced']);
        foreach (self::OPEN_FOR_VENDORS as $statuses) {
            array_push($answer['open'], ...$only($read('created', $openSince, $to, ['package_status' => $statuses]), self::OPEN_WORDS));
        }

        return $answer;
    }

    /**
     * Every parcel of one shop created on these days: prepaid ones and every
     * status included, which fetchPackages leaves out.
     *
     * Read only as that shop's own. An id the panel doesn't offer matches
     * nothing, and no id at all is every shop's parcels, so without one this
     * gives up. It also gives up rather than answer with half a list.
     *
     * @return DmsPackageRecord[]
     */
    public function fetchVendorParcels(DmsSyncConfig $config, DmsVendorAccount $vendor, string $from, string $to): array
    {
        $this->startBudget();

        $base = rtrim((string) $config->dms_base_url, '/');
        $client = $this->login($config, $base, $this->credentialFallback($config));
        $path = $base.$this->packagesPath($config);

        $form = $client->get($path);
        $id = $form->successful() ? $this->vendorFilterId($form->body(), $vendor) : null;
        if ($id === null) {
            throw new RuntimeException('The DMS vendor filter does not offer this shop.');
        }

        $dropped = [];
        $rows = 0;
        $found = $this->search($client, $path, $config, [
            'action' => 'search', 'match_with' => 'created', 'from_date' => $from, 'to_date' => $to, 'vendor' => $id,
        ], null, null, $dropped, $rows, $hasVendorColumn);
        if ($rows >= self::MAX_PAGES * self::PAGE_SIZE) {
            throw new RuntimeException('The DMS has more parcels than can be read at once.');
        }

        // The panel's filters fall open now and then, so each row's own shop decides.
        return $hasVendorColumn === false ? $found : array_values(array_filter(
            $found,
            fn (DmsPackageRecord $p) => VendorName::same($p->vendorName, $vendor->vendor_name),
        ));
    }

    /** What the panel's vendor filter calls this shop: our stored id if it is offered, else the one shop of that name. */
    private function vendorFilterId(string $html, DmsVendorAccount $vendor): ?string
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $html !== '' && $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $loaded) {
            return null;
        }

        $sameName = [];
        foreach ((new \DOMXPath($doc))->query('//select[@name="vendor"]/option') as $option) {
            $id = trim($option->getAttribute('value'));
            if (! ctype_digit($id)) {
                continue;
            }
            if ($id === (string) $vendor->dms_vendor_ref) {
                return $id;
            }
            if (VendorName::same($option->textContent, $vendor->vendor_name)) {
                $sameName[$id] = true;
            }
        }

        return count($sameName) === 1 ? (string) array_key_first($sameName) : null;
    }

    public function fetchPackages(
        DmsSyncConfig $config,
        string $from,
        string $to,
        ?DmsVendorAccount $vendor = null,
    ): array {
        if (! $config->dms_base_url) {
            throw new RuntimeException('DMS base URL is not configured.');
        }

        $this->startBudget();

        $base = rtrim($config->dms_base_url, '/');

        // Whose login, and whose rows, are separate questions. The $vendor
        // argument filters the report; the credential is the best one
        // available, which under vendor_key may be a vendor's own even when
        // this call is not about that vendor — see credentialFallback.
        $client = $this->login($config, $base, $vendor ?? $this->credentialFallback($config));
        $path = $base.$this->packagesPath($config);

        /*
         * Two questions, not one.
         *
         * Delivered COD is money collected and owed onward; a parcel still in
         * transit is money not collected yet. They are different numbers on a
         * vendor statement and the panel cannot answer both at once — its
         * status filter is a list, and its date filter means a different date
         * for each. So: one search per bucket.
         *
         * Both are filtered to Cash On Delivery. A prepaid parcel carries no
         * COD in either direction, so it belongs in neither figure, and
         * including the prepaid ones in "pending" would report money in flight
         * that was never going to be collected.
         */

        /*
         * The panel filters by vendor id, and only by id.
         *
         * `vendor=490` returns that shop's parcels; `vendor=AMORELLE` returns
         * "No Package Found" — the name is not a value this filter accepts, and
         * sending one asks for a vendor that does not exist rather than for no
         * filter at all. So a reference that is not a number is not a vendor id,
         * whatever else it may be, and the fetch is scoped by name afterwards
         * instead of being emptied at the source.
         */
        /*
         * And only an id this session's panel actually offers.
         *
         * The ids come from the vendor dropdown, and that dropdown is not the
         * same for everyone: signed in as the courier's admin it lists 762
         * shops, signed in as a shop's own login it lists 48. An id read from
         * one list and sent in the other's session matches no vendor, and the
         * panel answers "No Package Found" — nought rows, no error, exactly the
         * empty report that a connection with no traffic would produce.
         *
         * A shop's own login is already scoped to its own parcels by the panel,
         * so dropping the filter costs nothing there: the rows that come back
         * are the same rows, and ownVendorNames() still checks them.
         */
        $scopedAtSource = $vendor !== null
            && ctype_digit((string) $vendor->dms_vendor_ref)
            && $this->panelKnowsVendor($client, $path, (string) $vendor->dms_vendor_ref);

        $dropped = [];
        $rowsSeen = 0;
        $hasVendorColumn = null;
        $this->lastSearches = [];
        $this->knownVendorIds = null;

        $deliveredBucket = $from === $to ? self::STATUS_DELIVERED_DAY_BUCKET : self::STATUS_DELIVERED_BUCKET;

        $delivered =
            /*
             * Delivered, dated by when it was delivered — which is when the COD
             * was collected, and so the date the ledger must post against.
             * `match_with` is the panel's own control for which date the range
             * means; All Packages shows the created date in its table, so the
             * delivery date has to come from the range that selected the row.
             * Only when the range is a single day is that unambiguous, which is
             * exactly the shape the sync uses.
             */
            $this->search(
                $client,
                $path,
                $config,
                $this->packageQuery($config, $scopedAtSource ? $vendor : null, $from, $to, $deliveredBucket),
                $from === $to ? $to : null,
                $deliveredBucket,
                $dropped,
                $rowsSeen,
                $hasVendorColumn,
            );

        // Asked for a whole day, the panel also answers with that day's
        // cancelled, returned and online-paid parcels. Leaving those out is
        // the filter working, not a vocabulary this code failed to read, so
        // they do not count towards the "kept none of them" error below.
        if ($from === $to && $dropped !== [] && $this->allKnownAside(array_keys($dropped))) {
            $dropped = [];
            $rowsSeen = count($delivered);
        }

        $records = array_merge(
            $delivered,

            // Still moving, dated by when it was created — it has no delivery
            // date yet, which is the point of it.
            $this->search(
                $client,
                $path,
                $config,
                $this->packageQuery($config, $scopedAtSource ? $vendor : null, $from, $to, self::STATUS_PENDING_BUCKET),
                null,
                self::STATUS_PENDING_BUCKET,
                $dropped,
                $rowsSeen,
                $hasVendorColumn,
            ),

            // The same question again for the other family, because asking for
            // both at once makes the panel's filter fall open.
            $this->search(
                $client,
                $path,
                $config,
                $this->packageQuery($config, $scopedAtSource ? $vendor : null, $from, $to, self::STATUS_OUTCOME_BUCKET),
                null,
                self::STATUS_OUTCOME_BUCKET,
                $dropped,
                $rowsSeen,
                $hasVendorColumn,
            ),
        );

        /*
         * Rows came back, and every one was thrown away on its status.
         *
         * One search finding nothing it wants is ordinary — a shop with no
         * postponed parcels has none, and the panel may leak a few of somebody
         * else's kind while it is at it. All three finding nothing, out of rows
         * that were read and understood, is different: this sync's idea of what
         * the statuses are called does not match this panel's, and the result is
         * an empty report that reads as a quiet day. The same silence #242 took
         * out of the parse, one step further down.
         */
        if ($records === [] && $rowsSeen > 0) {
            throw new RuntimeException(
                'The report returned '.$rowsSeen.' row(s) and the fetch kept none of them. '
                    .($dropped !== []
                        ? 'Every one was read and thrown away on its status; the panel returned '
                            .implode(', ', array_keys($dropped)).'. It looks for delivered COD and '
                            .'for parcels still moving, so either these are all cancelled, returned '
                            .'or invoiced, or this panel words its statuses differently.'
                        : 'None of them were read as a package at all, and none were dropped on '
                            .'their status either — so the rows were seen and understood by neither '
                            .'step. That is this code\'s fault, not the panel\'s.')
            );
        }

        /*
         * Only when the panel could not do it for us.
         *
         * And loudly when it takes everything. The comment that stood here
         * said, correctly, that filtering by name after the fact "drops
         * everything whenever the courier spells the vendor differently than we
         * do" — and then dropped it in silence, which turned 48 packages that
         * had been fetched, parsed and status-checked into "there were simply
         * no packages in the last 30 days".
         *
         * Every other step that can empty the result now says so. This was the
         * last one that could not, and being last is why the report kept
         * surviving each fix and arriving unchanged.
         */
        /*
         * A report with no vendor column is already one vendor's.
         *
         * Nothing on those rows names a shop, so matching them by name rejects
         * every one. The login is the scope, the connection knows which vendor
         * it is, and saying so on the row is both true and what everything
         * downstream — the ledger, ownVendorNames() — needs in order to file it.
         */
        if ($vendor && $hasVendorColumn === false) {
            return array_map(
                fn (DmsPackageRecord $r) => $r->forVendor($vendor->vendor_name),
                $records,
            );
        }

        if ($vendor && ! $scopedAtSource) {
            $before = count($records);
            $records0 = $records;

            $records = array_values(array_filter(
                $records,
                fn (DmsPackageRecord $r) => VendorName::same($r->vendorName, $vendor->vendor_name),
            ));

            if ($records === [] && $before > 0) {
                throw new RuntimeException(
                    'The panel returned '.$before.' package(s) and none of them are "'
                        .$vendor->vendor_name.'". This login could not be scoped to that vendor at '
                        .'the source — the panel\'s vendor filter did not recognise the id we hold '
                        .'for it — so the rows were matched by name instead, and the names it sent '
                        .'were: '.$this->vendorNamesIn($records0 ?? []).'. Either this connection is '
                        .'pointed at a login that cannot see that shop, or the shop is named '
                        .'differently on the DMS than it is here.'
                );
            }
        }

        return $records;
    }

    /**
     * Where the package searches go.
     *
     * A configured path wins, except when it points at the Deliveries report.
     * The two are not interchangeable: everything this sends —
     * `payment_status`, `package_status[]`, `match_with`, `vendor` — is All
     * Packages' search form, and Deliveries neither offers those filters nor
     * lays its columns out the same way.
     *
     * Aimed at Deliveries the query still returns rows, which is what made it
     * so hard to see: the filters are ignored, the header row does not carry
     * the names the column resolver looks for, and it falls back to fixed
     * positions belonging to a different table. The result was 48 packages
     * whose "vendor" read `ganesh mandir`, `dhapakhel`, `british embassy` —
     * the customer address column, matched against a shop name, matching
     * nothing.
     *
     * 2026_09_04_000001 cleared this column once. Saving the settings form
     * afterwards writes back whatever it was showing, so the old value returns
     * unless the code declines it too.
     */
    private function packagesPath(DmsSyncConfig $config): string
    {
        $configured = $this->path($config->dms_packages_path, self::DEFAULT_PACKAGES_PATH);

        return rtrim($configured, '/') === self::DEFAULT_FETCH_PATH
            ? self::DEFAULT_PACKAGES_PATH
            : $configured;
    }

    /**
     * The distinct vendor names in a set of rows, for saying who did come back.
     *
     * @param  DmsPackageRecord[]  $records
     */
    private function vendorNamesIn(array $records): string
    {
        $names = collect($records)
            ->map(fn (DmsPackageRecord $r) => trim((string) $r->vendorName))
            ->filter()
            ->unique()
            ->values();

        return $names->isEmpty()
            ? '(none named)'
            : $names->take(12)->implode(', ').($names->count() > 12 ? ', …' : '');
    }

    /**
     * Whether this session's vendor filter would recognise that id.
     *
     * Read from the same select the ids were discovered from, in the session
     * doing the fetching — which is the whole point: the question is not "is
     * this a real vendor" but "is this a vendor *this login* can name".
     *
     * A page that cannot be read is not evidence either way, so the id is
     * trusted and sent. Refusing to scope on a failed lookup would silently
     * widen the fetch, which is the worse mistake of the two.
     */
    private function panelKnowsVendor(PendingRequest $client, string $path, string $ref): bool
    {
        if ($this->knownVendorIds === null) {
            $res = $client->get($path);

            $this->knownVendorIds = $res->successful()
                ? $this->vendorOptionIds($res->body())
                : [];
        }

        return $this->knownVendorIds === [] || in_array($ref, $this->knownVendorIds, true);
    }

    /**
     * The values of the vendor select, if the page has one.
     *
     * @return list<string>
     */
    private function vendorOptionIds(string $html): array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return [];
        }

        $ids = [];
        foreach ((new \DOMXPath($doc))->query('//select[@name="vendor"]/option') as $option) {
            $value = trim($option->getAttribute('value'));
            if (ctype_digit($value)) {
                $ids[] = $value;
            }
        }

        return $ids;
    }

    /**
     * Whether a row is one this search actually asked for.
     *
     * The status is read as the panel prints it, minus anything it appends —
     * an invoiced row reads "Invoiced # 24638", and the reference is not part
     * of the status.
     */
    private function wanted(DmsPackageRecord $record, ?string $bucket): bool
    {
        $allowed = self::BUCKET_STATUSES[$bucket] ?? null;

        if ($allowed === null) {
            return true; // no bucket named: an unfiltered read, nothing to check
        }

        return in_array($record->statusLabel(), $allowed, true);
    }

    /**
     * Whether every one of these statuses is one we know and leave out.
     *
     * A word nobody has seen before still counts as a mismatch, so a panel
     * that renames Delivered is reported rather than read as a quiet day.
     *
     * @param  string[]  $statuses
     */
    private function allKnownAside(array $statuses): bool
    {
        foreach ($statuses as $status) {
            $label = mb_strtolower((string) $status);

            if (RiderCodGroup::forStatus($label) === null
                && ! str_contains($label, 'return')
                && ! str_contains($label, 'rto')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The query one of the searches sends.
     *
     * Shared with the diagnostic on purpose. A probe that built its own
     * approximation of this could only ever diagnose itself — which is how an
     * empty fetch came to be blamed on a date format identical to the one being
     * sent.
     *
     * @return array<string, mixed>
     */
    private function packageQuery(
        DmsSyncConfig $config,
        ?DmsVendorAccount $vendor,
        string $from,
        string $to,
        string $bucket,
    ): array {
        $query = [
            'action' => 'search',
            'payment_status' => self::PAYMENT_STATUS_COD,
            'from_date' => $from,
            'to_date' => $to,
        ];

        if ($vendor !== null && ctype_digit((string) $vendor->dms_vendor_ref)) {
            $query['vendor'] = $vendor->dms_vendor_ref;
        }

        return match ($bucket) {
            // Delivered, dated by when it was delivered — which is when the COD
            // was collected, and so the date the ledger must post against.
            self::STATUS_DELIVERED_BUCKET => $query + [
                'match_with' => 'delivery_date_time',
                'package_status' => [self::STATUS_DELIVERED],
            ],
            // The same day's deliveries with no status named: see the bucket.
            self::STATUS_DELIVERED_DAY_BUCKET => $query + [
                'match_with' => 'delivery_date_time',
            ],
            // Still moving: it has no delivery date yet, which is the point.
            self::STATUS_OUTCOME_BUCKET => $query + [
                'match_with' => 'created',
                'package_status' => self::STATUS_PENDING_OUTCOME,
            ],
            default => $query + [
                'match_with' => 'created',
                'package_status' => self::STATUS_PENDING_MOVEMENT,
            ],
        };
    }

    // ── The clock ───────────────────────────────────────────────────────────

    /**
     * Start this scrape's budget. Called once per public fetch, not per page.
     */
    private function startBudget(): void
    {
        $this->deadline = microtime(true) + $this->budgetSeconds();
    }

    /**
     * How long this scrape gets.
     *
     * With nothing configured, PHP's own execution limit is the honest basis:
     * budgeting four minutes inside a request the server will end in thirty
     * seconds is no budget at all. Headroom comes off it so there is time left
     * to catch the failure and write it to the log — which is the entire point
     * of stopping early. A limit of 0 means no limit, which is the CLI where
     * the scheduled sync runs, and there the default applies.
     *
     * It is not a complete defence: PHP-FPM's request_terminate_timeout and the
     * web server's own read timeout are lower than max_execution_time on some
     * hosts and invisible from in here. That is what DMS_SCRAPE_BUDGET_SECONDS
     * is for, and why DmsSyncService still closes out runs that vanish anyway.
     */
    private function budgetSeconds(): int
    {
        $configured = (int) config('services.dms.scrape_budget_seconds', 0);

        // An explicit figure is taken at its word — the floor below exists only
        // so a budget *derived* from a very low execution limit cannot come out
        // uselessly small, and second-guessing an operator who set 5 would also
        // mean this limit could not be tested in under a quarter of a minute.
        if ($configured > 0) {
            return $configured;
        }

        $limit = (int) ini_get('max_execution_time');

        return $limit > 0
            ? max(self::MIN_BUDGET_SECONDS, $limit - self::BUDGET_HEADROOM_SECONDS)
            : self::DEFAULT_BUDGET_SECONDS;
    }

    /**
     * Stop if the budget is gone, naming where it ran out.
     *
     * Checked between requests rather than during one: a request already in
     * flight has its own timeout, and interrupting it would leave the session
     * in a state the next page cannot use. $doing is the message's whole value
     * — "it timed out" is not actionable, "it timed out on page 7 of the
     * pending search" says the range is too wide or the panel is too slow.
     *
     * No page is exempt, including the first. Letting each of the three
     * searches through its own first page would hand them three full read
     * timeouts past the deadline, which on a thirty-second request is the whole
     * problem back again — and a fetch that got only its delivered rows is not
     * a partial answer worth having, because the sync would book the pending
     * bucket as empty. Stopping with a reason beats finishing with a wrong one.
     */
    private function checkBudget(string $doing): void
    {
        if ($this->deadline === null || microtime(true) < $this->deadline) {
            return;
        }

        throw new RuntimeException(
            'The DMS scrape ran out of time after '.$this->budgetSeconds().'s, '.$doing.'. '
                .'The panel is answering too slowly for the amount being asked of it. Sync a '
                .'narrower date range, or raise DMS_SCRAPE_BUDGET_SECONDS in the server .env if '
                .'the host allows a longer request. This is a time limit this sync set for '
                .'itself, so that a run the web server kills cannot leave its log stuck on '
                .'"running" with nothing to explain it.'
        );
    }

    /**
     * One search, walked to its last page.
     *
     * @param  array<string, mixed>  $query
     * @param  string|null  $deliveredOn  stamped on every row, when the range says so
     * @return DmsPackageRecord[]
     */
    private function search(
        PendingRequest $client,
        string $path,
        DmsSyncConfig $config,
        array $query,
        ?string $deliveredOn = null,
        ?string $bucket = null,
        array &$dropped = [],
        int &$rowsSeen = 0,
        ?bool &$hasVendorColumn = null,
    ): array {
        $records = [];
        $before = $rowsSeen;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $this->checkBudget(
                'asking for page '.$page.' of the '.($bucket ?? 'unfiltered').' search'
                    .' (it had read '.($rowsSeen - $before).' row(s) of it by then)'
            );

            $res = $client->get($path, $query + ['page' => $page, 'limit' => self::PAGE_SIZE]);

            if (! $res->successful()) {
                throw new RuntimeException(
                    "DMS packages request failed: HTTP {$res->status()} from {$path}. Check the packages path."
                );
            }

            $html = $res->body();

            // Being bounced back to the login form means the session didn't
            // take — surface that rather than reporting zero deliveries.
            if (str_contains($html, 'name="password"') && ! str_contains($html, '<table')) {
                throw new RuntimeException('DMS session was rejected — check the credentials.');
            }

            $parsed = $this->parseTable($html, $config);
            if ($parsed === null) {
                throw new RuntimeException(
                    'Could not find the packages table in the DMS response — the page layout may have changed.'
                );
            }

            $rowsSeen += $parsed['rowCount'];
            $hasVendorColumn ??= $parsed['hasVendorColumn'];

            /*
             | The other half of the bounce check above, for a panel whose login
             | page has a table on it. That guard only fires when the response
             | has no table at all, which holds for this panel today and is luck
             | rather than reasoning.
             */
            if (str_contains($html, 'name="password"')
                && $this->recognisedColumns($parsed['headers']) === 0) {
                throw new RuntimeException('DMS session was rejected — check the credentials.');
            }

            /*
             | Rows we read but could not understand are not a quiet day. Every
             | way this parse can fail ends in zero records and no exception,
             | which reads as an empty report and is not one.
             */
            if ($parsed['rowCount'] > 0 && $parsed['records'] === []) {
                $seen = array_values(array_filter($parsed['headers']));

                throw new RuntimeException(
                    'Read '.$parsed['rowCount'].' row(s) from the packages report but could not '
                        .'read a package out of any of them — no row held a package number where one '
                        .'was expected. The columns found were: '
                        .($seen === [] ? '(the table has no header row)' : implode(' | ', $seen))
                        .'. The report\'s layout has probably changed.'
                );
            }

            foreach ($parsed['records'] as $record) {
                // The panel said what it was asked; this checks. Its status
                // filter falls open when the two families are mixed, and a row
                // the sync did not ask for has no business being counted —
                // a Delivered parcel among the pending ones is settled money
                // reported as still in flight.
                if (! $this->wanted($record, $bucket)) {
                    $label = $record->statusText();
                    $dropped[$label !== '' ? $label : '(blank)'] = true;

                    continue;
                }

                // Only a row that says it was delivered gets the range's date.
                // The search filtered to Delivered, so in practice that is all
                // of them — but stamping whatever came back would turn a row
                // the panel included by mistake into collected money.
                $records[] = $deliveredOn !== null
                    && $record->deliveryDate === null
                    && $record->isDelivered()
                        ? $record->deliveredOn($deliveredOn)
                        : $record;
            }

            // Last page: the panel returned fewer rows than we asked for.
            if ($parsed['rowCount'] < self::PAGE_SIZE) {
                break;
            }
        }

        $this->lastSearches[] = [
            'bucket' => $bucket ?? 'unfiltered',
            // The credential is not in here; the query is paths and filters.
            'query' => $query,
            'rows' => $rowsSeen - $before,
            'kept' => count($records),
        ];

        return $records;
    }

    /**
     * Which rider delivered each COD parcel, day by day, read off All Packages.
     *
     * This read the Deliveries report first, because its header says
     * Rider/Courier. On the live panel that report lists only parcels still on
     * their way, filtered by the day they were created, and its rows carry no
     * rider cell at all: the status sits where the header puts the rider. So
     * "Ready to Dispatch", "Ready to Deliver" and "In Transit" were stored as
     * three riders, and nobody who delivered anything appeared.
     *
     * The rider is a search filter, not a column. All Packages' `pickup_rider_id`
     * is the rider the parcel is with; checked against the live panel, it
     * accounts for 149 of the 152 COD parcels delivered on 20 Dec 2026, and a
     * parcel's own status log names the same rider as delivering it. So: one
     * search per rider per day for delivered COD parcels, dated by delivery,
     * and each row is that rider's.
     *
     * A search takes the panel a few seconds, and there are around eighty
     * riders, so they are asked four at a time and the scrape gets a longer
     * budget on the command line than a web request could give it.
     *
     * @return DmsPackageRecord[]
     */
    public function fetchRiderAssignments(DmsSyncConfig $config, string $from, string $to): array
    {
        [$client, $path, $riders] = $this->riderSession($config);
        $records = [];

        for ($day = CarbonImmutable::parse($from); $day->lte(CarbonImmutable::parse($to)); $day = $day->addDay()) {
            array_push($records, ...$this->deliveredOnDay($client, $path, $config, $riders, $day->toDateString()));
        }

        return $records;
    }

    /** {@inheritDoc} */
    public function fetchRiderDay(DmsSyncConfig $config, string $date, callable $wanted): array
    {
        [$client, $path, $all] = $this->riderSession($config);
        $riders = array_filter($all, $wanted);

        return $riders === [] ? ['cod' => [], 'prepaid' => []] : [
            'cod' => $this->deliveredOnDay($client, $path, $config, $riders, $date),
            'prepaid' => $this->prepaidOnDay($client, $path, $config, $riders, $date),
        ];
    }

    /** {@inheritDoc} */
    public function fetchRiderPrepaid(DmsSyncConfig $config, string $date, callable $wanted): array
    {
        [$client, $path, $all] = $this->riderSession($config);
        $riders = array_filter($all, $wanted);

        return $riders === [] ? [] : $this->prepaidOnDay($client, $path, $config, $riders, $date);
    }

    /**
     * Parcels already paid for that the DMS changed on one day, with the rider
     * holding each. One search per rider, any status: the row's word decides.
     *
     * @param  array<string, string>  $riders
     * @return DmsPackageRecord[]
     */
    private function prepaidOnDay(PendingRequest $client, string $path, DmsSyncConfig $config, array $riders, string $date): array
    {
        $records = [];
        $query = [
            'action' => 'search',
            'payment_status' => self::PAYMENT_STATUS_PAID,
            'match_with' => 'modified',
            'from_date' => $date,
            'to_date' => $date,
        ];
        foreach ($this->searchEachRider($client, $path, $config, $riders, $query, 'prepaid parcels on '.$date) as $id => $rows) {
            foreach ($rows as $row) {
                $records[] = $row->forRider($riders[$id])->statusChangedOn($date);
            }
        }

        return $records;
    }

    /**
     * @param  array<string, string>  $riders
     * @return DmsPackageRecord[]
     */
    private function deliveredOnDay(PendingRequest $client, string $path, DmsSyncConfig $config, array $riders, string $date): array
    {
        $records = [];
        // No status filter. A parcel delivered on this day reads
        // Delivered only until the office verifies it, then Verified, then
        // Invoiced; asking for Delivered alone lost more than half of a
        // day once it was a day old (20 Dec: 149 Delivered, 70 Verified,
        // 115 Invoiced). The three cannot be asked for together either:
        // a code under 100 with one over it makes the panel's filter fall
        // open. So every status comes back and the row's own word decides.
        $query = [
            'action' => 'search',
            'payment_status' => self::PAYMENT_STATUS_COD,
            'match_with' => 'delivery_date_time',
            'from_date' => $date,
            'to_date' => $date,
        ];

        foreach ($this->searchEachRider($client, $path, $config, $riders, $query, 'parcels on '.$date) as $id => $rows) {
            foreach ($rows as $row) {
                // Cash the rider collected (delivered, also once the
                // office verified or invoiced it), and the day's
                // Cancelled, Online Pay and Online Pay (Vendor) parcels,
                // which are shown apart and never counted as cash.
                $group = RiderCodGroup::forStatus($row->status);
                if ($group !== RiderCodGroup::CASH && ! in_array($group, RiderCodGroup::DAY_GROUPS, true)) {
                    continue;
                }

                $records[] = $row->forRider($riders[$id])->deliveredOn($date);
            }
        }

        return $records;
    }

    /**
     * Every COD parcel a rider holds now as Ready to Deliver, Postponed, Call
     * Not Received or Location Change.
     *
     * Read as it stands, not by day: a postponed parcel stays with the rider
     * until someone changes its status, and leaves the list the moment they
     * do. Searched by modified date over the last 60 days, because a search
     * with no dates quietly covers less. The two families of status are asked
     * for apart, for the reason fetchRiderAssignments gives.
     *
     * @return DmsPackageRecord[]
     */
    public function fetchRiderOpenParcels(DmsSyncConfig $config): array
    {
        [$client, $path, $riders] = $this->riderSession($config);
        $records = [];

        $base = [
            'action' => 'search',
            'payment_status' => self::PAYMENT_STATUS_COD,
            'match_with' => 'modified',
            'from_date' => now()->subDays(60)->toDateString(),
            'to_date' => now()->toDateString(),
        ];

        foreach ([['6'], ['103', '104', '111']] as $statuses) {
            $query = $base + ['package_status' => $statuses];
            $found = [];

            foreach ($this->searchEachRider($client, $path, $config, $riders, $query, 'open parcels') as $id => $rows) {
                foreach ($rows as $row) {
                    if (in_array(RiderCodGroup::forStatus($row->status), RiderCodGroup::OPEN_GROUPS, true)) {
                        $found[] = $row->forRider($riders[$id]);
                    }
                }
            }

            // The rows carry no date the status was set, and a rider's list
            // without one shows every parcel still out under every day. The
            // panel can say which day each was last changed: search day by
            // day, newest first, until every parcel found has its day.
            $days = $this->lastChangedDays($client, $path, $config, $statuses,
                array_map(fn ($r) => $r->packageNumber, $found));

            foreach ($found as $row) {
                $records[] = isset($days[$row->packageNumber]) ? $row->statusChangedOn($days[$row->packageNumber]) : $row;
            }
        }

        return $records;
    }

    /**
     * The day the panel last changed each of the given parcels, from a COD
     * search by modified date one day at a time, four days at once.
     *
     * @param  string[]  $statuses
     * @param  string[]  $packages
     * @return array<string, string> package number => Y-m-d
     */
    private function lastChangedDays(PendingRequest $client, string $path, DmsSyncConfig $config, array $statuses, array $packages): array
    {
        $wanted = array_fill_keys($packages, true);
        $days = [];
        $options = $client->getOptions();

        $dates = [];
        for ($d = CarbonImmutable::now(); count($dates) <= 60; $d = $d->subDay()) {
            $dates[] = $d->toDateString();
        }

        foreach (array_chunk($dates, 4) as $chunk) {
            if (array_diff_key($wanted, $days) === []) {
                break;
            }
            $this->checkBudget('reading the day each open parcel was last changed');

            $query = fn (string $date) => [
                'action' => 'search',
                'payment_status' => self::PAYMENT_STATUS_COD,
                'match_with' => 'modified',
                'from_date' => $date,
                'to_date' => $date,
                'package_status' => $statuses,
                'limit' => self::PAGE_SIZE,
            ];

            $responses = Http::pool(fn ($pool) => array_map(
                fn ($date) => $pool->as($date)->withOptions($options)->get($path, $query($date) + ['page' => 1]),
                $chunk,
            ));

            foreach ($chunk as $date) {
                $res = $responses[$date] ?? null;
                if (! $res instanceof Response || ! $res->successful()) {
                    throw new RuntimeException('The panel did not answer the search for parcels changed on '.$date.'.');
                }

                $parsed = $this->parseTable($res->body(), $config);
                if ($parsed === null) {
                    throw new RuntimeException('Could not find the packages table when reading parcels changed on '.$date.'.');
                }

                $rows = $parsed['records'];
                if ($parsed['rowCount'] >= self::PAGE_SIZE) {
                    $dropped = [];
                    $seen = 0;
                    $vendorColumn = null;
                    $q = $query($date);
                    unset($q['limit']);
                    $rows = $this->search($client, $path, $config, $q, null, null, $dropped, $seen, $vendorColumn);
                }

                foreach ($rows as $row) {
                    // Newest day first: a later day is never overwritten.
                    if (isset($wanted[$row->packageNumber]) && ! isset($days[$row->packageNumber])) {
                        $days[$row->packageNumber] = $date;
                    }
                }
            }
        }

        return $days;
    }

    /**
     * Signed in, the All Packages path, and the riders it can be searched by.
     *
     * @return array{0: PendingRequest, 1: string, 2: array<string, string>}
     */
    private function riderSession(DmsSyncConfig $config): array
    {
        if (! $config->dms_base_url) {
            throw new RuntimeException('DMS base URL is not configured.');
        }

        $this->deadline = microtime(true) + (PHP_SAPI === 'cli'
            ? max($this->budgetSeconds(), (int) config('services.dms.rider_budget_seconds', 900))
            : $this->budgetSeconds());

        $base = rtrim($config->dms_base_url, '/');
        $client = $this->login($config, $base, $this->credentialFallback($config));
        $path = $base.$this->packagesPath($config);

        $riders = $this->riderOptions($client->get($path)->body());

        if ($riders === []) {
            throw new RuntimeException(
                'All Packages offered no rider list to search by, so no parcel could be put against a '
                    .'rider. The panel may have renamed its rider filter, or this login cannot see it.'
            );
        }

        return [$client, $path, $riders];
    }

    /**
     * One search per rider, four at a time, every page of each.
     *
     * @param  array<string, string>  $riders
     * @param  array<string, mixed>  $query
     * @return array<string, DmsPackageRecord[]> rider id => rows
     */
    private function searchEachRider(PendingRequest $client, string $path, DmsSyncConfig $config, array $riders, array $query, string $what): array
    {
        $options = $client->getOptions();
        $query += ['limit' => self::PAGE_SIZE];
        $out = [];

        foreach (array_chunk($riders, 4, true) as $chunk) {
            $this->checkBudget('reading riders\' '.$what);

            $responses = Http::pool(fn ($pool) => array_map(
                fn ($id) => $pool->as((string) $id)
                    ->withOptions($options)
                    ->get($path, $query + ['pickup_rider_id' => $id, 'page' => 1]),
                array_keys($chunk),
            ));

            foreach ($chunk as $id => $name) {
                $res = $responses[(string) $id] ?? null;

                if (! $res instanceof Response || ! $res->successful()) {
                    throw new RuntimeException(
                        'The panel did not answer the search for '.$name.'\'s '.$what
                            .($res instanceof Response ? ' (HTTP '.$res->status().')' : '').'.'
                    );
                }

                $html = $res->body();
                if (str_contains($html, 'name="password"') && ! str_contains($html, '<table')) {
                    throw new RuntimeException('DMS session was rejected — check the credentials.');
                }

                $parsed = $this->parseTable($html, $config);
                if ($parsed === null) {
                    throw new RuntimeException(
                        'Could not find the packages table when reading '.$name.'\'s '.$what.' — the page layout may have changed.'
                    );
                }

                $rows = $parsed['records'];

                // A rider with a full page has more: walk the rest the way
                // every other search does. Unbucketed and undated, so the
                // statuses are sorted by the caller, as on the first page.
                if ($parsed['rowCount'] >= self::PAGE_SIZE) {
                    $dropped = [];
                    $seen = 0;
                    $vendorColumn = null;
                    $rows = $this->search($client, $path, $config, $query + ['pickup_rider_id' => $id],
                        null, null, $dropped, $seen, $vendorColumn);
                }

                $out[(string) $id] = $rows;
            }
        }

        return $out;
    }

    /**
     * The riders All Packages can be searched by: id => name, without the
     * branch the panel writes after each name.
     *
     * @return array<string, string>
     */
    private function riderOptions(string $html): array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return [];
        }

        $riders = [];
        foreach ((new \DOMXPath($doc))->query('//select[@name="pickup_rider_id"]/option') as $option) {
            $id = trim($option->getAttribute('value'));
            $name = VendorName::withoutBranch($option->textContent);

            if (ctype_digit($id) && $name !== '') {
                $riders[$id] = $name;
            }
        }

        return $riders;
    }

    /**
     * The panel exposes no machine-readable vendor list, so the vendors are
     * derived from the packages seen over the last month. That misses a vendor
     * with no recent shipments, which is acceptable for discovery — an operator
     * can always add one by hand.
     *
     * @return DmsVendorRecord[]
     */
    public function fetchVendors(DmsSyncConfig $config): array
    {
        if ($config->dms_base_url) {
            $fromPanel = $this->vendorsFromSearchForm($config);

            if ($fromPanel !== []) {
                return $fromPanel;
            }
        }

        return $this->vendorsFromPackages($config);
    }

    /**
     * The vendors the panel itself lists, with the ids its filter wants.
     *
     * Deriving them from packages was the only option while the vendor list was
     * believed not to exist — `/dmsadmin/vendor/lists` is a 404 and always was.
     * But the All Packages search form carries every vendor in a select, 762 of
     * them, each with the numeric id that `vendor=` accepts. Derived vendors had
     * no such id and fell back to the name, and a name in that filter matches
     * nothing at all, so a shop scoped by its own reference fetched zero rows.
     *
     * @return DmsVendorRecord[]
     */
    private function vendorsFromSearchForm(DmsSyncConfig $config): array
    {
        $base = rtrim((string) $config->dms_base_url, '/');
        $client = $this->login($config, $base, $this->credentialFallback($config));
        $res = $client->get($base.$this->packagesPath($config));

        if (! $res->successful()) {
            return [];
        }

        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$res->body());
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return [];
        }

        $vendors = [];

        foreach ((new \DOMXPath($doc))->query('//select[@name="vendor"]/option') as $option) {
            $id = trim($option->getAttribute('value'));
            $label = trim(preg_replace('/\s+/u', ' ', $option->textContent));

            // The empty "Select Vendor" placeholder, and anything else that is
            // not an id the filter would accept.
            if (! ctype_digit($id) || $label === '') {
                continue;
            }

            $vendors[] = new DmsVendorRecord(
                ref: $id,
                // The label carries the branch the courier files them under;
                // the package table prints the name alone, and so do we.
                name: VendorName::withoutBranch($label),
            );
        }

        return $vendors;
    }

    /**
     * Vendors as seen in the packages themselves.
     *
     * The fallback for a panel whose search form has no vendor list. It cannot
     * supply the panel's vendor id — there isn't one in a package row — so the
     * accounts it creates are scoped by name rather than at the source, and a
     * vendor with no recent parcels is missed entirely.
     *
     * @return DmsVendorRecord[]
     */
    private function vendorsFromPackages(DmsSyncConfig $config): array
    {
        $to = now()->toDateString();
        $from = now()->subDays(self::VENDOR_LOOKBACK_DAYS)->toDateString();

        $vendors = [];
        foreach ($this->fetchPackages($config, $from, $to) as $package) {
            $key = VendorName::key($package->vendorName);
            if ($key === '' || isset($vendors[$key])) {
                continue;
            }
            $vendors[$key] = new DmsVendorRecord(
                ref: $package->vendorRef ?? $package->vendorName,
                name: $package->vendorName,
            );
        }

        return array_values($vendors);
    }

    // ── Diagnosis ───────────────────────────────────────────────────────────

    /**
     * Why a report came back empty: nobody shipped, or we asked the wrong
     * question.
     *
     * Those two are the same screen — "0 package(s)" — and only one of them is
     * worth acting on. So when the filtered fetch finds nothing, ask the report
     * for everything it has. If that is empty too it really was a quiet day and
     * there is nothing to report. If it is not, our date filter is what removed
     * the rows, and the spelling that does work is worth naming rather than
     * leaving somebody to guess at param names.
     *
     * Diagnostic only: it is called from the connection test, never from a
     * sync. A sync that quietly fell back to an unfiltered fetch would ingest
     * whatever window the panel defaults to, which is a far worse failure than
     * reporting zero.
     */
    public function diagnoseEmptyReport(
        DmsSyncConfig $config,
        string $from,
        string $to,
        ?DmsVendorAccount $vendor = null,
    ): ?string {
        $base = rtrim((string) $config->dms_base_url, '/');
        $client = $this->login($config, $base, $this->credentialFallback($config));
        $path = $base.$this->packagesPath($config);

        $unfiltered = null;
        $landed = null;
        $last = null;

        $rowsFor = function (array $query) use ($client, $path, $config, &$unfiltered, &$landed, &$last): int {
            $res = $client->get($path, $query + ['action' => 'search', 'page' => 1, 'limit' => self::PAGE_SIZE]);

            if (! $res->successful()) {
                return 0;
            }

            if ($unfiltered === null) {
                $unfiltered = $res->body();
                $landed = $this->landedAt($res);
            }

            $last = $res->body();

            return $this->parseTable($res->body(), $config)['rowCount'] ?? 0;
        };

        // What the report holds when nothing is asked of it. Empty here and the
        // filters are not the story at all — describePage says which of the
        // remaining possibilities it is.
        if ($rowsFor([]) === 0) {
            return $this->describePage((string) $unfiltered, $path, $landed);
        }

        /*
         * The report has rows and the fetch found none, so one of the things
         * the fetch adds is removing them. Which one is a question with an
         * answer: put the whole query back, then take one filter off at a time
         * and see which restores the rows.
         *
         * This replaces guessing at date spellings. That guess reported "it
         * answers to from_date/to_date in Y-m-d, not the from_date/to_date in
         * Y-m-d this connection is sending" — a sentence naming the same thing
         * twice, because the dates were never what was wrong and the loop had
         * nothing else to blame.
         */
        /*
         * The vendor the fetch used, not one guessed at again.
         *
         * This recomputed `scopingVendor()`, which is only the same account the
         * fetch used when nothing else chose one — not when a vendor is named
         * on the test, and not under a per-vendor auth mode. So "the query the
         * sync sends" was a claim this could not make, and three rounds of
         * "the probe sees rows and the fetch does not" may be nothing more than
         * the two of them asking about different shops.
         */
        $vendor ??= $config->scopingVendor();
        $full = $this->packageQuery($config, $vendor, $from, $to, self::STATUS_DELIVERED_BUCKET);

        /*
         * The fetch's own query returns rows and the fetch kept none of them.
         *
         * This branch used to return null — "nothing to explain" — which was
         * wrong twice over: there is plainly something to explain, and saying
         * nothing left the connection test reporting a bare "0 packages" with
         * no way to tell an empty report from a parse that dropped everything.
         * The rows are right here; where they were lost is answerable.
         */
        if ($rowsFor($full) > 0) {
            return $this->describeLostRows((string) $last, $config);
        }

        foreach (['vendor', 'package_status', 'payment_status', 'match_with'] as $filter) {
            $without = $full;
            unset($without[$filter]);

            if ($without === $full || $rowsFor($without) === 0) {
                continue;
            }

            $was = $full[$filter];
            $was = is_array($was) ? implode(',', $was) : $was;

            return 'The report is not empty, and the dates are not what emptied it — dropping '
                ."`{$filter}` brings the rows back. This connection is sending {$filter}={$was}, "
                .'which the panel matches against nothing. '
                .($filter === 'vendor'
                    ? 'That filter takes the panel\'s own numeric vendor id: a name in it asks for '
                        .'a vendor that does not exist. Re-run vendor discovery to pick up the ids '
                        .'from the panel\'s vendor list.'
                    : 'Check that value against the panel\'s own search form.');
        }

        return 'The report has rows and the fetch finds none, and no single filter explains it — '
            .'removing each of vendor, package_status, payment_status and match_with in turn still '
            .'returns nothing. The search form is worth reading directly.';
    }

    /**
     * Rows arrived and none survived. Say which step ate them.
     *
     * Three things stand between a table row and a package: the row has to be
     * long enough to be a row at all, it has to yield a package number, and its
     * status has to be one the search asked for. Each drops rows silently and
     * on purpose, and any of them dropping every row looks identical from the
     * outside — a report that came back empty.
     */
    private function describeLostRows(string $html, DmsSyncConfig $config): string
    {
        $parsed = $this->parseTable($html, $config);

        if ($parsed === null) {
            return 'The query the sync sends returns rows, but no table could be read out of the '
                .'response it came back in.';
        }

        $rows = $parsed['rowCount'];
        $records = $parsed['records'];

        if ($records === []) {
            $headers = array_values(array_filter($parsed['headers']));

            return "The query the sync sends returns {$rows} row(s), and none of them could be read "
                .'as a package — no row held a package number where one was expected. The columns '
                .'found were: '.($headers === [] ? '(no header row)' : implode(' | ', array_slice($headers, 0, 16)))
                .'.';
        }

        $seen = [];
        foreach ($records as $record) {
            $label = $record->statusText();
            $seen[$label !== '' ? $label : '(blank)'] = true;
        }

        $kept = array_filter(
            $records,
            fn (DmsPackageRecord $r) => $this->wanted($r, self::STATUS_DELIVERED_BUCKET)
                || $this->wanted($r, self::STATUS_PENDING_BUCKET)
                || $this->wanted($r, self::STATUS_OUTCOME_BUCKET),
        );

        if ($kept === []) {
            return "The query the sync sends returns {$rows} row(s) and every one was read, but "
                .'none carries a status this sync collects. The statuses that came back were: '
                .implode(', ', array_keys($seen)).'. Delivered COD and the parcels still moving are '
                .'what it books; everything else — cancelled, returned, invoiced — is neither.';
        }

        return "The query the sync sends returns {$rows} row(s), ".count($kept).' of which carry a '
            .'status this sync collects ('.implode(', ', array_keys($seen)).'), and yet the fetch '
            .'kept none. That is a contradiction worth reporting rather than explaining away.';
    }

    /**
     * What actually came back, when what came back was nothing.
     *
     * "0 packages" says only that this code found no rows. Whether that is an
     * empty report, the wrong page, or a page that needs a search submitted
     * before it will render one is a question about the response, and the
     * response is right here.
     */
    /**
     * @param  string  $report  which report was asked for, named in the advice.
     *                          It said "deliveries" unconditionally, which on a
     *                          COD report failure sent somebody to check the
     *                          deliveries path — a setting that had nothing to
     *                          do with it.
     */
    private function describePage(string $html, string $path, ?string $landed = null, string $report = 'deliveries'): string
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return 'The report returned '.strlen($html).' bytes that could not be parsed as HTML.';
        }

        $xpath = new \DOMXPath($doc);
        $tables = $xpath->query('//table');

        $title = $xpath->query('//title')->item(0);
        $where = $title ? ' The page calls itself "'.trim($title->textContent).'".' : '';

        // A redirect away from the report is the answer, not a detail: the path
        // exists and resolves, and the panel declined to serve it.
        if ($landed !== null && ! str_contains($landed, parse_url($path, PHP_URL_PATH) ?: $path)) {
            return 'The request for '.$path.' was redirected to '.$landed.'.'.$where
                .' The path is right — the panel simply would not serve that report to this '
                .'account and sent it elsewhere, so what got parsed was whatever page it landed '
                .'on. This is a permission on the DMS login, not a setting here.';
        }

        if ($tables->length === 0) {
            return 'The report came back with no tables on it at all'.$where
                .' This is very likely not the '.$report.' report — check the '.$report.' path.';
        }

        $table = $this->deliveriesTable($xpath);
        $headers = array_values(array_filter($table ? $this->headerTexts($xpath, $table) : []));

        $rows = 0;
        foreach ($tables as $t) {
            if ($t instanceof \DOMElement) {
                $rows += $xpath->query('./tbody/tr[td] | ./tr[td]', $t)->length;
            }
        }

        $recognised = $this->recognisedColumns($headers);

        $found = $headers === []
            ? 'no header row'
            : 'columns: '.implode(' | ', array_slice($headers, 0, 16));

        if ($recognised === 0) {
            return 'Asked for the whole report with no date range and got '.$tables->length
                .' table(s) carrying '.$rows.' row(s), none of which look like the '
                .$report.' report — the best match has '.$found.'.'.$where
                .' The '.$report.' path is probably pointing at the wrong page.';
        }

        return 'Asked for the whole report with no date range and it is empty too: '
            .$tables->length.' table(s), '.$rows.' row(s), and the one being read is the right '
            .'report ('.$found.'). So the date filter is not the problem — this login sees no '
            .$report.' rows at all. Either the report needs its search submitted before it '
            .'lists anything, or this account cannot see them.'.$where;
    }

    // ── Login ───────────────────────────────────────────────────────────────

    /**
     * Fetch the login page, take its form action and CSRF token, and post the
     * credentials. Reading the action off the form rather than hardcoding it
     * means a moved login endpoint doesn't break the sync.
     */
    /**
     * A vendor account to borrow a login from, when the config has none.
     *
     * Under vendor_key the credential legitimately lives on the vendor row, and
     * some calls have no vendor to hand — vendor discovery most of all, which is
     * the first thing the connection test runs. Signing in with the config's
     * blank username there failed before the per-vendor path was ever reached,
     * so a correctly-filled vendor login still reported a rejected password.
     *
     * Safe because the Deliveries report is company-wide: the panel has no
     * vendor filter on it, so any valid login sees the same rows. Which vendor's
     * login opens the session does not change what the session can read.
     */
    private function credentialFallback(DmsSyncConfig $config): ?DmsVendorAccount
    {
        // The rule lives with the credential it chooses, so the DMS Sync page
        // can say whose login this will be before anything is sent.
        return DmsCredentials::fallbackVendor($config);
    }

    /**
     * A signed-in session on the panel, for a report this class does not read
     * itself. Same login, same errors, one place that knows how.
     */
    public function openSession(DmsSyncConfig $config): PendingRequest
    {
        return $this->login($config, rtrim((string) $config->dms_base_url, '/'), $this->credentialFallback($config));
    }

    private function login(DmsSyncConfig $config, string $base, ?DmsVendorAccount $vendor = null): PendingRequest
    {
        $credentials = DmsCredentials::resolve($config, $vendor);

        /*
         | Said before anything is sent, because the panel cannot tell us this.
         |
         | Posting two blanks at a login form gets the form back, which this
         | code then reported as "login was rejected — check the username and
         | password" — sending people to check a username that was never there,
         | on a connection holding an API key it believed was the credential.
         |
         | The DMS is an admin panel with no JSON API. A key cannot sign into a
         | form, so a connection carrying only a key is misconfigured in one of
         | two ways, and the message names both rather than guessing which.
         */
        if (! $credentials->hasLogin()) {
            throw new RuntimeException(
                $credentials->hasApiKey()
                    ? 'This connection has an API key but no username. The DMS is an admin panel with '
                        .'no JSON API, so the sync signs in through its login form — set a DMS username '
                        .'and password, or switch the driver to "Its JSON API" if this host really serves one.'
                    : 'No DMS username is configured for this connection.'
            );
        }

        $jar = new CookieJar;
        $client = Http::connectTimeout(10)->timeout(60)
            // Redirects are followed, as they must be — signing in is one. But
            // where a request ended up is evidence: a panel that will not let
            // this account open a report sends it to the dashboard instead, and
            // following that silently turns a refusal into an empty report.
            ->withOptions([
                'cookies' => $jar,
                'allow_redirects' => ['max' => 5, 'track_redirects' => true],
            ])
            ->withHeaders(['User-Agent' => 'PackrsAccounting/1.0 (+dms-sync)']);

        $loginPath = $this->path($config->dms_login_path, self::DEFAULT_LOGIN_PATH);
        $page = $client->get($base.$loginPath);

        if (! $page->successful()) {
            throw new RuntimeException(
                'DMS login page failed: HTTP '.$page->status().' from GET '.$base.$loginPath
                    .'. Check the base URL and login path.'
            );
        }

        $html = $page->body();
        $action = $this->loginAction($html, $base, $loginPath);

        /*
         | The identifier is trimmed; the password is not.
         |
         | Nobody's DMS sign-in begins or ends with a space, so sending one is
         | only ever a paste artefact, and the panel answers it the same way it
         | answers a wrong password — which sends somebody to re-type a
         | credential that was already right.
         |
         | The password is left byte-exact on purpose. Trimming it would be
         | guessing at somebody's secret, and a password that really does end in
         | a space would then be unenterable with no way to tell. So that one is
         | reported instead of altered: see credentialShapeNote.
         */
        $username = trim((string) $credentials->username);
        $payload = ['username' => $username, 'password' => $credentials->password];

        if ($token = $this->csrfToken($html)) {
            $payload['csrf_test_name'] = $token;
        }

        $res = $client->asForm()->post($action, $payload);

        if (! $res->successful()) {
            throw new RuntimeException(
                'DMS login failed: HTTP '.$res->status()." from POST {$action}".'. Check the credentials.'
            );
        }

        // CodeIgniter re-renders the login form on a bad password rather than
        // returning an error status, so a password field in the response is
        // the real failure signal.
        if (str_contains($res->body(), 'name="password"')) {
            /*
             | Name what was tried, and what the form asked for.
             |
             | "Check the username and password" is true of every rejection and
             | therefore no help with any of them. The one thing this code knows
             | that the operator does not is which of the several credentials on
             | the connection it actually signed with — under vendor_key that may
             | be a vendor row's rather than the config's.
             |
             | The hint comes off the form itself rather than being written down
             | here: this panel labels the field "E-mail / Mobile Number", so a
             | connection storing a short user id was never going to be accepted,
             | and a different DMS will say something different.
             */
            $said = $this->panelError($res->body());
            $hint = $this->usernameHint($html);

            throw new RuntimeException(
                'DMS login was rejected for '.$this->describe($config, $credentials->username, $vendor)
                    .($said ? '. The DMS said: "'.$said.'"' : '')
                    .($hint ? ". Its sign-in field asks for \"{$hint}\"" : '')
                    .'.'
                    .$this->credentialShapeNote($hint, $username, $credentials->password)
            );
        }

        return $client;
    }

    /**
     * The panel's own words for why it said no.
     *
     * It renders them and this code was throwing them away, leaving a message
     * assembled entirely from what we already knew — a static template with the
     * configured identifier interpolated into it, which reads like a diagnosis
     * and is not one. The observed markup is
     *
     *     <div class="alert alert-danger" role="alert">
     *         Incorrect e-mail, mobile number, or password.
     *     </div>
     *
     * so "did the DMS actually reject this credential, or did we never reach
     * its auth handler?" was answerable from the response all along.
     *
     * Matched on the alert role and the danger class rather than on the wording,
     * which is this panel's and will not be another's. Capped, because an error
     * region containing a whole page is not a message.
     */
    private function panelError(string $html): ?string
    {
        if (! preg_match('/<div[^>]*(?:role=["\']alert["\']|class=["\'][^"\']*alert-danger[^"\']*["\'])[^>]*>(.*?)<\/div>/is', $html, $m)) {
            return null;
        }

        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[1]))));

        return $text === '' || mb_strlen($text) > 200 ? null : $text;
    }

    /**
     * What the login form calls the thing it wants in the username field.
     *
     * Read off the live page because it is the panel's own words, and because
     * a DMS that labels it differently should say so in its own terms.
     */
    private function usernameHint(string $html): ?string
    {
        if (! preg_match('/<input[^>]*name=["\']username["\'][^>]*>/is', $html, $input)) {
            return null;
        }

        if (preg_match('/placeholder=["\']([^"\']+)["\']/i', $input[0], $m)) {
            return trim(html_entity_decode($m[1]));
        }

        return null;
    }

    /**
     * Which credential signed, said plainly enough to go looking for it.
     *
     * Decided by comparing with the config rather than by whether a vendor was
     * passed: under vendor_key a vendor row without its own login falls back to
     * the connection's, and naming the vendor there would send somebody to edit
     * a row that had nothing to do with it.
     */
    private function describe(
        DmsSyncConfig $config,
        ?string $username,
        ?DmsVendorAccount $vendor = null,
    ): string {
        if ($username === $config->dms_username) {
            return '"'.$username.'" (the connection\'s own sign-in)';
        }

        /*
         | Which vendor's, by name.
         |
         | "A vendor account's sign-in" was true and unusable. Under vendor_key
         | the sync borrows whichever active account has a username, ordered by
         | name — so on a connection with several of them, being told a vendor
         | login was rejected leaves somebody opening rows one at a time looking
         | for the wrong one. The row is known at the point of failure, so it is
         | named.
         */
        return '"'.$username.'" ('.($vendor
            ? 'the sign-in saved on the vendor account "'.$vendor->vendor_name.'", '
                .'not the connection\'s own'
            : 'a vendor account\'s sign-in').')';
    }

    /**
     * What is wrong with the credential's shape, when something is.
     *
     * A rejection quoted from the panel says the pair was not accepted; it does
     * not say why, and the panel cannot know. Two causes are visible from here
     * with certainty rather than guesswork, and both are ordinary mistakes:
     * something that is not an e-mail address saved in a field the form says
     * must be one, and whitespace carried in on a paste. Saying so turns "check
     * the credentials" into one specific thing to change.
     */
    private function credentialShapeNote(?string $hint, string $username, ?string $password): string
    {
        $notes = [];

        if ($hint !== null && $username !== '' && $this->cannotBeWhatTheFormAsks($hint, $username)) {
            $notes[] = 'The sign-in saved here is "'.$username.'", which is neither an e-mail '
                .'address nor a mobile number, so this panel cannot accept it whatever the '
                .'password is — that looks like a DMS user id or a shop code saved where the '
                .'login e-mail belongs.';
        }

        if ($password !== null && $password !== '' && $password !== trim($password)) {
            $notes[] = 'The saved password begins or ends with a space or a line break, and was '
                .'sent that way. If it was pasted in, that alone is enough to be rejected: '
                .'re-enter it without the stray character.';
        }

        return $notes === [] ? '' : ' '.implode(' ', $notes);
    }

    /**
     * Whether the stored identifier could never satisfy the form's own label.
     *
     * Judged only against what the panel says it wants, and only for the two
     * shapes it can be judged on. A form asking for something this does not
     * recognise gets no opinion: a false accusation here would send somebody to
     * change a credential that was correct, which is the exact failure this
     * whole message exists to stop.
     */
    private function cannotBeWhatTheFormAsks(string $hint, string $username): bool
    {
        $hint = strtolower($hint);
        $wantsEmail = str_contains($hint, 'mail');
        $wantsPhone = str_contains($hint, 'mobile') || str_contains($hint, 'phone');

        if (! $wantsEmail && ! $wantsPhone) {
            return false;
        }

        if ($wantsEmail && str_contains($username, '@')) {
            return false;
        }

        // A mobile number, loosely: seven digits once punctuation is out. Loose
        // on purpose — country codes, spaces and dashes are all somebody's idea
        // of how to write one, and the question is only whether this could be a
        // number at all.
        if ($wantsPhone && strlen((string) preg_replace('/\D/', '', $username)) >= 7) {
            return false;
        }

        return true;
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

    // ── Parsing ─────────────────────────────────────────────────────────────

    /**
     * @return array{records: array<int, DmsPackageRecord>, rowCount: int}|null
     */
    private function parseTable(string $html, DmsSyncConfig $config): ?array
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

        $table = $this->deliveriesTable($xpath);
        if (! $table instanceof \DOMElement) {
            return null;
        }

        $cols = $this->resolveColumns($xpath, $table);

        $records = [];
        $rowCount = 0;

        // `tr[td]` rather than `tbody/tr`: the panel is hand-written HTML and a
        // table whose rows sit directly under <table> is perfectly ordinary.
        // Requiring a tbody found no rows there and reported an empty report —
        // indistinguishable from a quiet day. Restricting to rows that hold td
        // keeps header rows out without depending on thead either.
        foreach ($xpath->query('./tbody/tr[td] | ./tr[td]', $table) as $tr) {
            $cells = [];
            foreach ($xpath->query('./td', $tr) as $td) {
                $cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
            }
            if (count($cells) < 5) {
                continue; // "no records" placeholder row
            }
            $rowCount++;

            if ($record = $this->toPackage($cells, $cols, $config)) {
                $records[] = $record;
            }
        }

        return [
            'records' => $records,
            'rowCount' => $rowCount,
            // Whether the report named a vendor column at all. When it does
            // not, the login is scoped to one vendor and every row is theirs.
            'hasVendorColumn' => isset($cols['vendor']),
            // Carried up so a report that yielded nothing can say what it saw.
            'headers' => $this->headerTexts($xpath, $table),
        ];
    }

    /**
     * The table holding the deliveries, which is not reliably the first one.
     *
     * This took `//table` item(0). An admin page is full of tables — filters,
     * summaries, layout — and picking the wrong one yields a parse that finds
     * no rows and reports an empty report, which reads as "no deliveries that
     * day" and is not.
     *
     * Scored on how many of the report's own column names a table's headers
     * carry, so the choice is made on evidence rather than document order. No
     * table scoring at all falls back to the first, which is the old behaviour
     * and still better than giving up.
     */
    private function deliveriesTable(\DOMXPath $xpath): ?\DOMElement
    {
        $tables = $xpath->query('//table');

        $best = null;
        $bestScore = 0;

        foreach ($tables as $table) {
            if (! $table instanceof \DOMElement) {
                continue;
            }

            $score = $this->recognisedColumns($this->headerTexts($xpath, $table));

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $table;
            }
        }

        $first = $tables->item(0);

        return $best ?? ($first instanceof \DOMElement ? $first : null);
    }

    /**
     * The URL a response ended up at, when that is not where it was asked for.
     *
     * Guzzle records the chain when track_redirects is on. Following redirects
     * is right — signing in is one — but discarding the fact loses the clearest
     * signal a panel gives: it answers a report this account may not open by
     * sending it somewhere else, and the page that arrives is a perfectly valid
     * page that simply is not the report.
     */
    private function landedAt(Response $res): ?string
    {
        $history = $res->header('X-Guzzle-Redirect-History');

        if ($history === '') {
            return null;
        }

        $hops = array_values(array_filter(array_map('trim', explode(',', $history))));

        return $hops === [] ? null : end($hops);
    }

    /**
     * How many of the report's own column names a header row carries.
     *
     * One measure, three users: choosing the right table, telling a bounced
     * session from an empty report, and describing a page that turned out to be
     * neither. They must agree, or the diagnosis contradicts the parse.
     *
     * @param  array<int, string>  $headers
     */
    private function recognisedColumns(array $headers): int
    {
        $joined = implode(' ', $headers);

        if ($joined === '') {
            return 0;
        }

        $found = 0;
        foreach (array_keys(self::COLUMN_HINTS) as $needle) {
            if (str_contains($joined, $needle)) {
                $found++;
            }
        }

        return $found;
    }

    /**
     * A table's header cells, lowercased.
     *
     * Reads th wherever it sits, not only inside thead: the panel does not
     * always use one, and a header row of th directly under the table is still
     * a header row.
     *
     * @return array<int, string>
     */
    private function headerTexts(\DOMXPath $xpath, \DOMElement $table): array
    {
        $headers = [];

        foreach ($xpath->query('.//th', $table) as $i => $th) {
            $headers[$i] = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $th->textContent)));
        }

        return $headers;
    }

    /** @return array<string, int> */
    private function resolveColumns(\DOMXPath $xpath, \DOMElement $table): array
    {
        $headers = $this->headerTexts($xpath, $table);

        $cols = [];

        foreach (self::COLUMN_HINTS as $needle => $field) {
            if (isset($cols[$field])) {
                continue;
            }

            foreach ($headers as $i => $text) {
                if ($text !== '' && str_contains($text, $needle)) {
                    $cols[$field] = $i;
                    break;
                }
            }
        }

        /*
         * All or nothing. Never a header row plus a guess for what it omits.
         *
         * This started from the fixed positions and let the headers overwrite
         * what they named — so a column the header did not mention silently
         * kept a position belonging to a different table. This login's report
         * has no Vendor Name column, reasonably enough: it is scoped to one
         * vendor, so every row is that vendor's. Position 4 there is the
         * customer's address, and 83 of this shop's own parcels came back with
         * their vendor reading `ganesh mandir`, `dhapakhel`, `chabahil`, and
         * matched against a shop name, matched nothing.
         *
         * A table with no header row at all still gets the positions, because
         * then there is nothing to contradict them.
         */
        return $cols === [] ? self::COLUMN_FALLBACK : $cols;
    }

    /** @param array<int, string> $cells */
    private function toPackage(array $cells, array $cols, DmsSyncConfig $config): ?DmsPackageRecord
    {
        $cell = fn (string $field) => $cells[$cols[$field] ?? -1] ?? '';

        $packageNo = $this->clean($cell('package_no'));

        // Without a package number the row can't be upserted or traced later.
        if ($packageNo === null) {
            return null;
        }

        $amount = $this->number($cell('amount'));

        return new DmsPackageRecord(
            packageNumber: $packageNo,
            vendorName: $this->clean($cell('vendor')) ?? 'Unknown',
            vendorRef: null,
            customerName: $this->clean($cell('customer')),
            customerPhone: $this->clean($cell('mobile')),
            customerAddress: $this->clean($cell('address'), 1000),
            branch: $this->clean($cell('branch')) ?? $config->branch_name,
            packageType: $this->clean($cell('package_type')),
            status: $this->clean($cell('status')),
            codAmount: $amount ?? 0.0,
            deliveryCharge: null,
            riderName: $this->clean($cell('rider')),
            riderRef: null,
            createdDate: $this->date($cell('created_date')),
            deliveryDate: $this->date($cell('delivery_date')),
            // `amount_raw` is null when the cell wouldn't parse, which
            // fetchDeliveries uses to tell "no COD" from "unreadable".
            raw: ['amount_raw' => $amount, 'cells' => $cells],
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
            return CarbonImmutable::parse(str_replace('/', '-', $v))->toDateString();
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

    private function clean(string $v, int $max = 255): ?string
    {
        $v = trim($v);

        return $v === '' || $v === '-' ? null : mb_substr($v, 0, $max);
    }

    private function path(?string $configured, string $default): string
    {
        $p = trim((string) $configured);

        return '/'.ltrim($p !== '' ? $p : $default, '/');
    }

    // ── COD report ──────────────────────────────────────────────────────────

    /** The report's figures, as the panel's own data link names them. */
    public const COD_REPORT_COUNTS = [
        'total_packages', 'total_cancelled_packages', 'total_ongoing_packages',
        'total_left_for_invoice', 'total_invoiced_packages',
    ];

    public const COD_REPORT_AMOUNTS = [
        'total_release_cod_amount', 'total_ongoing_cod_amount', 'total_ready_to_bill_amount',
        'total_invoiced_amount', 'total_delivery_charges_earned', 'total_pending_delivery_charges',
        'total_actual_payment_to_be_collected',
    ];

    /**
     * The panel's COD report: one line per vendor, every page of it.
     *
     * The report page itself is an empty table. The panel fills it in the
     * browser from a JSON link beside it:
     *
     *   GET {base}/dmsadmin/reports/load-cod-report
     *         ?from_date=&to_date=&vendor=&limit=&page=
     *   → {success, data: [{sn, vendor_name, last_package_created_date,
     *       total_packages, ..., total_actual_payment_to_be_collected}],
     *      totals: {...}, totalRows, currentPage, totalPages, limit}
     *
     * The earlier reader parsed the page's HTML for one line per parcel, a
     * layout guessed before the page was ever seen. Against the live panel it
     * found an empty table every time. This reads what the page reads.
     *
     * An empty vendor is "All Vendors", as on the panel's own form.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, vendor: ?string, pages: int, total_rows: int}
     */
    public function fetchCodReport(
        DmsSyncConfig $config,
        string $fromDate,
        string $toDate,
        ?string $vendorRef = null,
        int $pageSize = self::PAGE_SIZE,
    ): array {
        $this->startBudget();

        $base = rtrim((string) $config->dms_base_url, '/');
        $client = $this->login($config, $base, $this->credentialFallback($config));
        $reportPath = $base.$this->path($config->dms_cod_report_path ?? null, self::DEFAULT_COD_REPORT_PATH);
        $dataPath = $this->codReportDataPath($reportPath);

        $vendor = $this->codReportVendorRef($config, $client, $reportPath, $vendorRef);
        if ($pageSize > self::PAGE_SIZE) {
            // The panel adds up every vendor for each page it gives. One large page asks for that
            // once, and may take longer than an ordinary one.
            $client->timeout(self::LARGE_PAGE_TIMEOUT_SECONDS);
        }

        $rows = [];
        $totals = [];
        $totalRows = 0;
        $page = 1;

        for (; $page <= self::MAX_PAGES; $page++) {
            $this->checkBudget('asking for page '.$page.' of the COD report');

            $res = $client
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
                ->get($dataPath, [
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                    'vendor' => $vendor ?? '',
                    'limit' => $pageSize,
                    'page' => $page,
                ]);

            $json = $this->codReportJson($res, $dataPath);

            foreach ((array) ($json['data'] ?? []) as $line) {
                if (is_array($line) && trim((string) ($line['vendor_name'] ?? '')) !== '') {
                    $rows[] = $line;
                }
            }

            $totals = is_array($json['totals'] ?? null) ? $json['totals'] : $totals;
            $totalRows = (int) ($json['totalRows'] ?? count($rows));
            $lastPage = max(1, (int) ($json['totalPages'] ?? 1));

            if ($page >= $lastPage || ($json['data'] ?? []) === []) {
                break;
            }
        }

        return [
            'rows' => $rows,
            'totals' => $totals,
            'vendor' => $vendor,
            'pages' => min($page, self::MAX_PAGES),
            'total_rows' => $totalRows,
        ];
    }

    /**
     * What one request to the report's data link answers, without storing it.
     *
     * @return array<string, mixed>
     */
    public function probeCodReport(
        DmsSyncConfig $config,
        string $fromDate,
        string $toDate,
        ?string $vendorRef = null,
    ): array {
        $this->startBudget();

        $base = rtrim((string) $config->dms_base_url, '/');
        $client = $this->login($config, $base, $this->credentialFallback($config));
        $reportPath = $base.$this->path($config->dms_cod_report_path ?? null, self::DEFAULT_COD_REPORT_PATH);
        $dataPath = $this->codReportDataPath($reportPath);
        $vendor = $this->codReportVendorRef($config, $client, $reportPath, $vendorRef);

        $res = $client
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($dataPath, [
                'from_date' => $fromDate, 'to_date' => $toDate,
                'vendor' => $vendor ?? '', 'limit' => 5, 'page' => 1,
            ]);

        try {
            $json = $this->codReportJson($res, $dataPath);
        } catch (RuntimeException $e) {
            return [
                'found' => false,
                'url' => $dataPath,
                'landed' => $this->landedAt($res),
                'description' => $e->getMessage(),
                'tables' => [],
                'headers' => [],
                'mapped' => [],
                'unmapped' => [],
                'rowCount' => 0,
                'sample' => [],
            ];
        }

        $first = (array) (($json['data'] ?? [])[0] ?? []);
        $known = array_merge(['sn', 'vendor_name', 'last_package_created_date'], self::COD_REPORT_COUNTS, self::COD_REPORT_AMOUNTS);

        return [
            'found' => true,
            'url' => $dataPath,
            'landed' => $this->landedAt($res),
            'headers' => array_keys($first),
            'mapped' => array_values(array_intersect(array_keys($first), $known)),
            'unmapped' => array_values(array_diff(array_keys($first), $known)),
            'rowCount' => (int) ($json['totalRows'] ?? 0),
            'sample' => $first,
        ];
    }

    /** The data link sits beside the report page: …/cod-report → …/load-cod-report. */
    private function codReportDataPath(string $reportPath): string
    {
        $slash = strrpos($reportPath, '/');
        $dir = $slash === false ? '' : substr($reportPath, 0, $slash);
        $name = $slash === false ? $reportPath : substr($reportPath, $slash + 1);

        return $dir.'/'.(str_starts_with($name, 'load-') ? $name : 'load-'.$name);
    }

    /** @return array<string, mixed> */
    private function codReportJson(Response $res, string $dataPath): array
    {
        if (! $res->successful()) {
            $landed = $this->landedAt($res);

            throw new RuntimeException(
                "DMS COD report request failed: HTTP {$res->status()} from {$dataPath}."
                    .($landed ? " It ended up at {$landed}." : '')
                    .' Check the COD report path on the connection.'
            );
        }

        $body = $res->body();
        $json = json_decode($body, true);

        if (! is_array($json)) {
            if (str_contains($body, 'name="password"')) {
                throw new RuntimeException('DMS session was rejected — check the credentials.');
            }

            throw new RuntimeException(
                'The COD report data link at '.$dataPath.' did not answer with data. '
                    .$this->describePage($body, $dataPath, $this->landedAt($res), 'COD report')
            );
        }

        if (($json['success'] ?? true) === false) {
            throw new RuntimeException(
                'The panel refused the COD report'
                    .(is_string($json['message'] ?? null) ? ': '.$json['message'] : '.')
            );
        }

        return $json;
    }

    /**
     * The vendor account a typed name means, or null.
     *
     * It compared the name exactly, in lower case, against the panel's name
     * only. The panel files a shop as "DEDA COLLECTION (Head Office)" and the
     * books call it "deda colllection", so neither the panel's name nor the one
     * from the cash-out sheet ever matched, and the report could not be pulled
     * for a vendor that was plainly there.
     *
     * In order, stopping at the first that gives exactly one account: the same
     * shop by {@see VendorName::same} against the panel's or the cash-out name,
     * then the same once loosened (case, spacing, punctuation, a doubled
     * letter), then a single account within a typo or two. Two accounts equally
     * close is no answer, so it is left to the caller to list them.
     *
     * @param  \Illuminate\Support\Collection<int, DmsVendorAccount>  $accounts
     */
    private function vendorAccountNamed($accounts, string $given): ?DmsVendorAccount
    {
        $names = fn (DmsVendorAccount $a) => array_filter([$a->vendor_name, $a->cashout_vendor_name]);

        $only = function ($found) {
            $found = $found->unique('id')->values();

            return $found->count() === 1 ? $found->first() : null;
        };

        $exact = $accounts->filter(fn ($a) => collect($names($a))->contains(fn ($n) => VendorName::same($n, $given)));
        if ($exact->isNotEmpty()) {
            return $only($exact);
        }

        $loose = $accounts->filter(fn ($a) => collect($names($a))->contains(
            fn ($n) => VendorName::looseKey($n) !== '' && VendorName::looseKey($n) === VendorName::looseKey($given)
        ));
        if ($loose->isNotEmpty()) {
            return $only($loose);
        }

        $allowed = max(1, intdiv(mb_strlen(VendorName::looseKey($given)), 6));
        $close = $accounts->filter(fn ($a) => collect($names($a))->contains(
            fn ($n) => VendorName::distance($n, $given) <= $allowed
        ));

        if ($close->isNotEmpty()) {
            return $only($close);
        }

        // The start of a name, as in "deda" for Deda Collection, when only one
        // shop starts that way. Four letters at least, or "a" would pick one.
        $start = VendorName::looseKey($given);
        if (mb_strlen($start) < 4) {
            return null;
        }

        return $only($accounts->filter(fn ($a) => collect($names($a))->contains(
            fn ($n) => str_starts_with(VendorName::looseKey($n), $start)
        )));
    }

    /**
     * Up to five accounts nearest a name, as "Name (id 123)", for the error.
     *
     * @param  \Illuminate\Support\Collection<int, DmsVendorAccount>  $accounts
     * @return list<string>
     */
    private function nearestVendorAccounts($accounts, string $given): array
    {
        return $accounts
            ->map(fn (DmsVendorAccount $a) => [
                'account' => $a,
                'distance' => min(array_map(
                    fn ($n) => VendorName::distance($n, $given),
                    array_filter([$a->vendor_name, $a->cashout_vendor_name]) ?: [''],
                )),
            ])
            ->map(fn ($r) => collect([$r['account']->vendor_name, $r['account']->cashout_vendor_name])
                ->filter()
                ->contains(fn ($n) => VendorName::looseKey($given) !== ''
                    && str_starts_with(VendorName::looseKey($n), VendorName::looseKey($given)))
                ? ['account' => $r['account'], 'distance' => 0]
                : $r)
            ->filter(fn ($r) => $r['distance'] <= max(3, intdiv(mb_strlen(VendorName::looseKey($given)), 2)))
            ->sortBy('distance')
            ->take(5)
            ->map(fn ($r) => $r['account']->vendor_name
                .(ctype_digit((string) $r['account']->dms_vendor_ref) ? ' (id '.$r['account']->dms_vendor_ref.')' : ''))
            ->values()
            ->all();
    }

    /**
     * The vendor id to ask the report for, or null for all vendors.
     *
     * Empty means all vendors on a courier's connection, which is what the
     * panel's own form does. It used to mean "the first vendor account with an
     * id", so a courier pulling the whole report silently got one shop's line.
     * A vendor's own connection still asks for its own shop.
     *
     * A name is looked up in the vendor accounts the app holds first, then in
     * the panel's own vendor list on the report page, which carries every
     * vendor with its id, so a shop nobody has discovered yet is still found.
     */
    private function codReportVendorRef(DmsSyncConfig $config, PendingRequest $client, string $reportPath, ?string $given): ?string
    {
        $given = trim((string) $given);

        if ($given !== '' && ctype_digit($given)) {
            return $given;
        }

        $accounts = DmsVendorAccount::where('company_id', $config->company_id)->get();

        if ($given === '') {
            if (! $config->isVendorSide()) {
                return null;
            }

            $own = $accounts->first(fn (DmsVendorAccount $a) => ctype_digit((string) $a->dms_vendor_ref));

            return $own ? (string) $own->dms_vendor_ref : null;
        }

        $match = $this->vendorAccountNamed($accounts, $given);
        if ($match && ctype_digit((string) $match->dms_vendor_ref)) {
            return (string) $match->dms_vendor_ref;
        }

        $panel = $this->codReportVendorOptions($client, $reportPath);
        $panelMatch = $this->vendorAccountNamed($panel, $given);
        if ($panelMatch) {
            return (string) $panelMatch->dms_vendor_ref;
        }

        $near = $this->nearestVendorAccounts($panel->isNotEmpty() ? $panel : $accounts, $given);

        throw new RuntimeException(
            'No vendor on the panel matches "'.$given.'". '
                .($near !== []
                    ? 'Closest: '.implode(', ', $near).'. Pick one of these, or type'
                    : 'Type')
                .' the numeric vendor id from the panel, or leave the box empty for all vendors.'
        );
    }

    /**
     * The vendors the report's own form offers, as unsaved accounts so the
     * same name matching applies to both lists.
     *
     * @return \Illuminate\Support\Collection<int, DmsVendorAccount>
     */
    private function codReportVendorOptions(PendingRequest $client, string $reportPath)
    {
        $res = $client->get($reportPath);
        if (! $res->successful()) {
            return collect();
        }

        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$res->body());
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return collect();
        }

        $accounts = collect();
        foreach ((new \DOMXPath($doc))->query('//select[@name="vendor"]/option') as $option) {
            $id = trim($option->getAttribute('value'));
            $name = VendorName::withoutBranch($option->textContent);

            if (ctype_digit($id) && $name !== '') {
                $account = new DmsVendorAccount(['vendor_name' => $name, 'dms_vendor_ref' => $id]);
                $account->setAttribute('id', 'panel-'.$id);
                $accounts->push($account);
            }
        }

        return $accounts;
    }
}
