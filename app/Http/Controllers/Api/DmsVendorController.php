<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsPackage;
use App\Models\DmsParcelStatus;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\DmsVendorLedgerEntry;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\DmsPackageSyncService;
use App\Services\Dms\DmsProviders;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

/**
 * The vendor and package side of the DMS integration: what was shipped, what
 * COD it carried, and what we owe each vendor as a result.
 *
 * Read routes serve stored data only — none of them calls the DMS, so a slow or
 * unreachable DMS can't hang a page. The one route that does reach out is
 * `discoverVendors`, and it is explicitly triggered.
 */
class DmsVendorController extends Controller
{
    /**
     * How far back the connection test looks.
     *
     * A single day answers "were there deliveries on this exact date", which is
     * not the question the button is asked. A month is long enough that any
     * connection carrying real traffic returns something, and short enough that
     * the panel answers it quickly.
     */
    private const TEST_LOOKBACK_DAYS = 30;

    /**
     * Packages, newest delivery first, filtered by the usual things an operator
     * is actually looking for.
     *
     * Deliberately paginated rather than complete: a busy company books
     * thousands of packages a month and the page only ever renders a window.
     */
    /**
     * COD that has not reached the shop yet, in the two states it can be in.
     *
     * The packages endpoint pages through parcels; this answers the question a
     * vendor actually asks, which is how much money is still out there. Two
     * buckets, because they are owed at different points and arrive at
     * different times:
     *
     *   in transit  — nobody has collected this COD yet, and it may still fail.
     *   collected   — the customer has paid the rider; the courier is holding
     *                 it until the next settlement.
     *
     * "Settled" is measured against the settlements actually completed rather
     * than a per-parcel flag, because no DMS marks a parcel as cashed out — a
     * courier settles a batch, not a package.
     */
    public function codPosition(Request $request, $companyId)
    {
        // Access is the route's `feature:dms_sync,view`, as it is for every
        // sibling here. `hasCompanyAccess` would be stricter than the rest of
        // this controller and would turn away a super admin, who has no
        // membership row anywhere.
        Company::findOrFail($companyId);

        $base = DmsPackage::where('company_id', $companyId)
            // A parcel that came back carries no COD, whatever its dates say.
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhere(function ($q2) {
                        foreach (['cancel', 'return', 'rto'] as $word) {
                            $q2->where('status', 'not like', "%{$word}%");
                        }
                    });
            });

        // Complementary by construction: a parcel is delivered or it is still
        // carrying its COD, and nothing may fall into both or neither.
        $inTransit = (clone $base)->stillInFlight();
        $delivered = (clone $base)->delivered();
        $deliveredTotal = round((float) (clone $delivered)->sum('cod_amount'), 2);

        /*
         * Both sides of the subtraction must cover the same time.
         *
         * This took every completed cashout ever against the parcels this
         * portal happens to hold, and the parcels are a recent window — the
         * sync keeps what it has fetched, the cashouts go back to the
         * beginning. Sixty-two lakh settled over the years, less a month of
         * collections, is minus sixty-two lakh, which reads as the courier
         * owing the shop nothing and the shop owing the courier a fortune.
         *
         * So the settled figure is bounded by the earliest parcel held. It
         * answers the same question over the same period, and `since` says
         * which period that is rather than leaving it to be assumed.
         */
        $since = DmsPackage::where('company_id', $companyId)->min('created_date');

        $settled = round((float) CodCashout::where('company_id', $companyId)
            ->where('status', 'completed')
            ->when($since, fn ($q) => $q->whereDateFrom('date', $since))
            ->sum('collection_amount'), 2);

        $inTransitCod = round((float) (clone $inTransit)->sum('cod_amount'), 2);

        return response()->json([
            'in_transit' => [
                'parcels' => (clone $inTransit)->count(),
                'cod' => $inTransitCod,
            ],
            'collected' => [
                'parcels' => (clone $delivered)->count(),
                'cod' => $deliveredTotal,
            ],
            'settled_to_you' => $settled,
            // Cash the courier has actually taken and not yet handed over.
            // A parcel out for delivery is not in this: nobody has paid for it.
            'awaiting_settlement' => round($deliveredTotal - $settled, 2),
            /*
             * And the whole of what has not reached the shop yet.
             *
             * The card is headed "COD still to reach you", and until now the
             * only total on it answered a narrower question — what has been
             * collected and not settled. Money on a bike has not reached the
             * shop either, and a vendor asking "how much is outstanding" means
             * both halves.
             */
            'still_to_reach_you' => round($inTransitCod + $deliveredTotal - $settled, 2),
            // The period both figures above cover, being the earliest parcel
            // this portal holds. Everything here is "since then", not all time.
            'since' => $since,
            'last_synced_at' => DmsSyncConfig::where('company_id', $companyId)
                ->value('last_sync_at')?->toIso8601String(),
        ]);
    }

    public function packages(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'vendor' => ['nullable', 'string', 'max:255'],
            'rider' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:255'],
            'delivered_only' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = DmsPackage::forCompany($companyId)
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDateFrom('delivery_date', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDateUpTo('delivery_date', $to))
            ->when($filters['vendor'] ?? null, fn ($q, $v) => $q->where('vendor_name', $v))
            ->when($filters['rider'] ?? null, fn ($q, $r) => $q->where('rider_name', $r))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['delivered_only'] ?? false, fn ($q) => $q->delivered())
            ->when($filters['search'] ?? null, function ($q, $search) {
                $like = '%'.$search.'%';
                $q->where(fn ($w) => $w
                    ->where('package_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like));
            })
            // Undelivered packages have no delivery date; keep them visible at
            // the top rather than buried by a NULL sort.
            ->orderByRaw('delivery_date IS NULL DESC')
            ->orderBy('delivery_date', 'desc')
            ->orderBy('package_number');

        return response()->json($query->paginate($filters['per_page'] ?? 50));
    }

    /**
     * Parcels of the shops whose statuses are followed, prepaid ones included.
     *
     * `search` takes several numbers or names with commas between them, and each
     * row says in `matched` which of them found it. The receiver's phone can be
     * searched and is not shown.
     */
    public function parcelStatus(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'vendor' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:2000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $terms = array_values(array_filter(array_map(trim(...), explode(',', $filters['search'] ?? '')), fn ($t) => $t !== ''));

        $page = DmsParcelStatus::where('company_id', $companyId)
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDateFrom('created_date', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDateUpTo('created_date', $to))
            ->when($filters['vendor'] ?? null, fn ($q, $v) => $q->where('vendor_key', VendorName::key($v)))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when(filled($filters['search'] ?? null), fn ($q) => $q->where(function ($any) use ($terms) {
                // Only commas: nothing was asked for, so nothing is found.
                $any->whereRaw('1 = 0');
                foreach ($terms as $term) {
                    $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
                    foreach (['package_number', 'customer_name', 'customer_phone'] as $column) {
                        $any->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$like]);
                    }
                }
            }))
            ->orderByDesc('created_date')
            ->orderBy('package_number')
            ->paginate($filters['per_page'] ?? 50);

        $page->through(fn (DmsParcelStatus $p) => $p->toArray() + ['matched' => array_values(array_filter(
            $terms,
            fn ($t) => mb_stripos($p->package_number.' '.$p->customer_name.' '.$p->customer_phone, $t) !== false,
        ))]);

        return response()->json($page);
    }

    /** One package by its DMS package number, with its vendor mapping. */
    public function package($companyId, string $packageNumber)
    {
        Company::findOrFail($companyId);

        $package = DmsPackage::forCompany($companyId)
            ->where('package_number', $packageNumber)
            ->with('vendorAccount')
            ->firstOrFail();

        return response()->json($package);
    }

    /**
     * Summary per vendor over a date range: packages, COD collected, and the
     * outstanding balance we owe them.
     *
     * The balance is the full ledger to date, not the range — an operator
     * paying a vendor needs to know the total owed, not the slice on screen.
     */
    public function vendors(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $accounts = DmsVendorAccount::where('company_id', $companyId)
            ->with('vendor:id,name')
            ->orderBy('vendor_name')
            ->get();

        $totals = DmsPackage::forCompany($companyId)
            ->delivered()
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDateFrom('delivery_date', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDateUpTo('delivery_date', $to))
            ->selectRaw('vendor_name, COUNT(*) as package_count, SUM(cod_amount) as cod_total')
            ->groupBy('vendor_name')
            ->get()
            ->keyBy(fn ($row) => mb_strtolower(trim($row->vendor_name)));

        $balances = DmsVendorLedgerEntry::where('company_id', $companyId)
            ->selectRaw('vendor_name, SUM(amount) as balance')
            ->groupBy('vendor_name')
            ->get()
            ->keyBy(fn ($row) => mb_strtolower(trim($row->vendor_name)));

        // A vendor can appear in the packages without an account row — the DMS
        // knows it, we just haven't mapped it yet. Show it rather than hide it,
        // otherwise its COD silently goes missing from the totals.
        $known = $accounts->map(fn ($a) => [
            'id' => $a->id,
            'dms_vendor_ref' => $a->dms_vendor_ref,
            'vendor_name' => $a->vendor_name,
            'vendor_id' => $a->vendor_id,
            'mapped_vendor' => $a->vendor?->name,
            'cashout_vendor_name' => $a->cashout_vendor_name,
            'commission_rate' => $a->commission_rate,
            'is_active' => $a->is_active,
            'track_parcels' => (bool) $a->track_parcels,
            'last_synced_at' => $a->last_synced_at,
        ]);

        $accountKeys = $accounts->map(fn ($a) => mb_strtolower(trim($a->vendor_name)))->all();

        $unmapped = $totals->keys()
            ->diff($accountKeys)
            ->map(fn ($key) => [
                'id' => null,
                'dms_vendor_ref' => null,
                'vendor_name' => $totals[$key]->vendor_name,
                'vendor_id' => null,
                'mapped_vendor' => null,
                'cashout_vendor_name' => null,
                'commission_rate' => null,
                'is_active' => true,
                'track_parcels' => false,
                'last_synced_at' => null,
            ])
            ->values();

        $rows = $known->concat($unmapped)->map(function (array $row) use ($totals, $balances) {
            $key = mb_strtolower(trim($row['vendor_name']));

            return $row + [
                'package_count' => (int) ($totals[$key]->package_count ?? 0),
                'cod_total' => round((float) ($totals[$key]->cod_total ?? 0), 2),
                'outstanding_balance' => round((float) ($balances[$key]->balance ?? 0), 2),
            ];
        })->sortBy('vendor_name')->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * A vendor's COD statement: every ledger movement in the range, the opening
     * balance before it, and the closing balance after.
     */
    public function statement(Request $request, $companyId, string $vendorAccountId)
    {
        Company::findOrFail($companyId);

        $account = DmsVendorAccount::where('company_id', $companyId)->findOrFail($vendorAccountId);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $base = DmsVendorLedgerEntry::where('company_id', $companyId)
            ->forVendor($account->vendor_name);

        $opening = $filters['from'] ?? null
            ? (float) (clone $base)->whereDateBefore('date', $filters['from'])->sum('amount')
            : 0.0;

        $entries = (clone $base)
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDateFrom('date', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDateUpTo('date', $to))
            ->orderBy('date')
            ->orderBy('created_at')
            ->get();

        // Running balance is computed here rather than stored, so a backdated
        // entry can't leave the column stale.
        $running = $opening;
        $lines = $entries->map(function (DmsVendorLedgerEntry $entry) use (&$running) {
            $running += (float) $entry->amount;

            return [
                'id' => $entry->id,
                'date' => $entry->date?->toDateString(),
                'entry_type' => $entry->entry_type,
                'amount' => (float) $entry->amount,
                'package_count' => $entry->package_count,
                'description' => $entry->description,
                'source' => $entry->source,
                'transaction_id' => $entry->transaction_id,
                'balance' => round($running, 2),
            ];
        });

        return response()->json([
            'vendor' => [
                'id' => $account->id,
                'vendor_name' => $account->vendor_name,
                'dms_vendor_ref' => $account->dms_vendor_ref,
                'commission_rate' => $account->commission_rate,
            ],
            // The same figure is money we owe (courier) or money owed to us
            // (vendor shop). Stating which avoids the statement being read
            // backwards on a vendor-side company.
            'balance_label' => $account->config?->balanceLabel() ?? 'payable',
            'opening_balance' => round($opening, 2),
            'closing_balance' => round($running, 2),
            'entries' => $lines,
        ]);
    }

    /**
     * Update how a DMS vendor maps into the books. The DMS owns the vendor's
     * name and ref, so neither is editable here.
     */
    public function updateVendor(Request $request, $companyId, string $vendorAccountId)
    {
        Company::findOrFail($companyId);

        $account = DmsVendorAccount::where('company_id', $companyId)->findOrFail($vendorAccountId);

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid', Rule::exists('vendors', 'id')->where('company_id', $companyId)],
            'cashout_vendor_name' => ['nullable', 'string', 'max:255'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $account->fill($validated)->save();

        return response()->json($account->fresh('vendor'));
    }

    /**
     * Follow every parcel of a shop, or stop.
     *
     * By name, because a courier that never listed its vendors knows a shop
     * only from its parcels. That shop gets its record here. Not on a shop's
     * own connection: there each record is a name whose parcels it books.
     */
    public function followShop(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $data = $request->validate([
            'vendor_name' => ['required', 'string', 'max:255'],
            'followed' => ['required', 'boolean'],
        ]);
        $config = DmsSyncConfig::where('company_id', $companyId)->first();
        if (! $config) {
            return response()->json(['message' => 'DMS sync is not configured for this company.'], 422);
        }

        $account = DmsVendorAccount::where('config_id', $config->id)->get()
            ->first(fn (DmsVendorAccount $a) => VendorName::same($a->vendor_name, $data['vendor_name']));
        if (! $account) {
            $name = DmsPackage::forCompany($companyId)->where('vendor_name', $data['vendor_name'])->value('vendor_name');
            if ($name === null || $config->isVendorSide()) {
                return response()->json(['message' => 'This connection has no shop of that name.'], 422);
            }
            // The name stands in for the DMS's own id, as it does until the vendors are listed.
            $account = new DmsVendorAccount([
                'company_id' => $companyId, 'config_id' => $config->id,
                'dms_vendor_ref' => $name, 'vendor_name' => $name, 'is_active' => true,
            ]);
        }
        $account->track_parcels = $data['followed'];
        $account->save();

        return response()->json(['vendor_name' => $account->vendor_name, 'track_parcels' => $account->track_parcels]);
    }

    /**
     * Dry-run the connection: authenticate, fetch a day of vendors and
     * packages, and report what came back — without writing a single row.
     *
     * Its real job is validating the field mapping. There is no published DMS
     * spec, so `HttpDmsClient::PACKAGE_FIELDS` lists candidate key names and
     * hopes one matches. This returns the raw keys the DMS actually sent
     * alongside what we managed to map, and names the keys we ignored — so a
     * wrong guess shows up as "0 packages, and here are the 14 keys we didn't
     * recognise" rather than as a silently empty sync.
     */
    public function testConnection(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json(['message' => 'DMS sync is not configured for this company.'], 422);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'between:1,365'],
            // Test one shop rather than whatever the connection resolves to.
            // Which vendor is being asked for has been the open question for
            // several rounds; naming it settles it instead of inferring it.
            'vendor_account_id' => ['nullable', 'uuid'],
        ]);

        /*
         * A window, not a day.
         *
         * Testing a single date against a courier that ships a handful of
         * parcels most days finds nothing and reports "0 packages", which is
         * true and useless — it cannot tell a working connection from a broken
         * one, which is the entire question being asked. Sixty days back is
         * long enough that a connection with any traffic at all shows some.
         *
         * The sync is untouched: it still works one date at a time, because it
         * rewrites that date's ledger and posts against it.
         */
        $date = $validated['date'] ?? now()->toDateString();
        $days = $validated['days'] ?? self::TEST_LOOKBACK_DAYS;
        $from = CarbonImmutable::parse($date)->subDays($days - 1)->toDateString();

        $client = app(DmsClientFactory::class)->for($config);

        // Deliberately NOT gated on services.dms.live_sync: this is a
        // user-initiated diagnostic whose whole job is reporting whether the
        // credentials and paths work. Refusing to run would leave a misconfigured
        // .env undiagnosable from the UI. The flag governs unattended traffic.
        try {
            $vendors = $client instanceof DmsVendorClient ? $client->fetchVendors($config) : [];

            // Under a per-vendor auth mode the fetch needs a vendor; use the
            // first configured account so the test exercises the real path.
            // Whoever was named, else whoever the connection resolves to.
            $chosen = filled($validated['vendor_account_id'] ?? null)
                ? DmsVendorAccount::where('config_id', $config->id)
                    ->whereKey($validated['vendor_account_id'])
                    ->first()
                : null;

            $account = $chosen ?? ($config->fetchesPerVendor()
                ? DmsVendorAccount::where('config_id', $config->id)->where('is_active', true)->first()
                // A shop under `master` still knows which vendor it is, and the
                // panel filters by that id — so the test exercises the same
                // scoped fetch the sync will run, not a broader one.
                : $config->scopingVendor());

            if ($config->fetchesPerVendor() && ! $account) {
                return response()->json([
                    'ok' => false,
                    'message' => "Auth mode '{$config->authMode()}' fetches per vendor, but no vendor "
                        .'accounts exist yet. Run vendor discovery first.',
                    'vendors_found' => count($vendors),
                    'checked' => [
                        'driver' => class_basename($client),
                        'base_url' => $config->dms_base_url,
                        'login_path' => $config->loginPath(),
                        'packages_path' => $config->packagesPath(),
                        'vendors_path' => $config->vendorsPath() ?? '(none — vendors derived from packages)',
                        'auth_mode' => $config->authMode(),
                        'credential' => $this->credentialKind($config),
                    ],
                ], 422);
            }

            $packages = $client instanceof DmsVendorClient
                ? $client->fetchPackages($config, $from, $date, $account)
                : [];
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'checked' => [
                    // Which client asked. A connection given API paths but read
                    // by the scraper fails with a 404 that looks like a wrong
                    // path, and this is the line that says otherwise.
                    'driver' => class_basename($client),
                    'base_url' => $config->dms_base_url,
                    'login_path' => $config->loginPath(),
                    'packages_path' => $config->packagesPath(),
                    'vendors_path' => $config->vendorsPath() ?? '(none — vendors derived from packages)',
                    'auth_mode' => $config->authMode(),
                    'credential' => $this->credentialKind($config),
                ],
            ], 422);
        }

        $sample = $packages[0] ?? null;

        // Endpoints beyond the DMS contract that this provider also serves.
        // A link that lists vendors but cannot read the financial position is
        // not a working link for an accounts department — it simply fails
        // later, at month end, when nobody is watching the screen that would
        // have told them.
        $extra = $this->probeExtras($config);

        /*
         * How much of what the login can see is actually this company's.
         *
         * The fetch above is deliberately unscoped — the diagnostic's job is
         * reporting what the credential opens, and hiding the other vendors
         * would hide the very thing worth knowing. But the sync books only this
         * company's rows, so reporting one number for both would have the test
         * promise packages the sync then drops.
         *
         * A courier owns every row, so `own` is null and these two agree.
         */
        $own = $config->ownVendorNames();

        $mine = $own === null ? $packages : array_values(array_filter(
            $packages,
            fn ($p) => in_array(mb_strtolower(trim((string) $p->vendorName)), $own, true),
        ));

        $foreign = count($packages) - count($mine);

        /*
         * "0 packages" has two causes and one appearance.
         *
         * A day with no deliveries and a fetch whose filter matches nothing
         * look identical on this screen, and only one of them is worth acting
         * on. When nothing came back, ask the report what it holds unfiltered —
         * if it holds rows, the filter removed them, and that is a different
         * problem with a different fix.
         *
         * Only when the result is empty, so a working connection pays nothing
         * for it, and only from here — a sync must never fall back to an
         * unfiltered fetch.
         */
        $emptyReport = $packages === [] && $client instanceof ScrapingDmsClient
            ? $this->diagnoseEmptyReport($client, $config, $from, $date, $account)
            : null;

        /*
         * Fold the trace into the sentence, not only the payload.
         *
         * The per-search detail added in #255 renders in a panel the installed
         * Android app does not have — it carries its own frontend build and does
         * not pick up a web deploy. Three rounds of asking for that block have
         * come back without it, which is a fair sign it is not on the screen
         * being read. `warning` is a plain string every build already shows.
         */
        if ($emptyReport !== null && $client instanceof ScrapingDmsClient && $client->lastSearches !== []) {
            $emptyReport .= ' | What the fetch asked: '.collect($client->lastSearches)
                ->map(fn (array $s) => $s['bucket'].' → '.$s['rows'].' row(s), '.$s['kept'].' kept ['
                    .collect($s['query'])
                        ->map(fn ($v, $k) => $k.'='.(is_array($v) ? implode(',', $v) : $v))
                        ->implode(' ').']')
                ->implode(' ; ');
        }

        return response()->json([
            'ok' => true,
            'date' => $date,
            // The window actually searched, so "0 packages" is readable.
            'from_date' => $from,
            'days' => $days,
            // Which vendor the fetch was actually scoped to, if any.
            'vendor_scope' => $account?->only(['id', 'vendor_name', 'dms_vendor_ref']),
            /*
             * What each search asked and what came back.
             *
             * The probe kept reporting rows for a query while the fetch
             * reported none for what should have been the same query, and
             * nobody could see the two side by side. Now they are.
             */
            'searches' => $client instanceof ScrapingDmsClient ? $client->lastSearches : [],
            'provider' => $config->provider(),
            'extra_checks' => $extra,
            'auth_mode' => $config->authMode(),
            'perspective' => $config->side(),
            'credential' => $this->credentialKind($config),
            'driver' => class_basename($client),
            'vendors_found' => count($vendors),
            'vendor_names' => array_slice(array_map(fn ($v) => $v->name, $vendors), 0, 20),
            'packages_found' => count($packages),
            // What the sync would actually take, when that is fewer.
            'packages_for_this_company' => $own === null ? null : count($mine),
            'delivered' => count(array_filter($mine, fn ($p) => $p->isDelivered())),
            'cod_total' => round(array_sum(array_map(
                fn ($p) => $p->isDelivered() ? $p->codAmount : 0,
                $mine,
            )), 2),
            'mapping' => $sample ? $this->mappingReport($sample) : null,
            'warning' => match (true) {
                ! config('services.dms.live_sync') => 'Scheduled and manual syncs are switched off '
                    .'(DMS_LIVE_SYNC_ENABLED=false). This test still ran.',
                // The thing you cannot see from a package count alone: this
                // login opens more than this company's own parcels.
                $foreign > 0 => "This login can see {$foreign} package(s) belonging to other vendors. "
                    .'The sync books only this company\'s, so those are ignored — but the credential '
                    .'is a shared one, not a scoped one.',
                $own !== null && $mine === [] && $packages !== [] => 'None of the packages this login '
                    .'can see are this company\'s. Check the vendor name on the DMS vendor account.',
                $emptyReport !== null => $emptyReport,
                default => null,
            },
        ]);
    }

    /**
     * Ask why the report was empty, without letting the asking break the test.
     *
     * It signs in again and makes several more requests, so a failure here is
     * worth swallowing: the connection test has already succeeded, and turning
     * a successful test into an error because a diagnostic could not run would
     * be the diagnostic doing harm.
     */
    private function diagnoseEmptyReport(ScrapingDmsClient $client, DmsSyncConfig $config, string $from, string $date, ?DmsVendorAccount $vendor): ?string
    {
        try {
            return $client->diagnoseEmptyReport($config, $from, $date, $vendor);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Check the endpoints a provider serves beyond the DMS contract.
     *
     * Reported per endpoint rather than folded into the overall result: a
     * feed whose vendor list works and whose financials 404 is a real and
     * specific problem, and "connection failed" would send whoever is
     * configuring it back to the credentials, which are fine.
     *
     * @return list<array<string, mixed>>
     */
    private function probeExtras(DmsSyncConfig $config): array
    {
        $provider = DmsProviders::find($config->provider());
        $checks = $provider['extra_checks'] ?? [];

        if ($checks === []) {
            return [];
        }

        $base = rtrim($config->dms_base_url, '/');
        $key = $config->dms_api_key;

        $results = [];

        foreach ($checks as $path => $label) {
            try {
                $request = Http::connectTimeout(5)->timeout(15)->acceptJson();

                if (filled($key)) {
                    $request = $request->withToken($key)->withHeaders(['X-API-KEY' => $key]);
                }

                $response = $request->get($base.$path);

                $results[] = [
                    'label' => $label,
                    'path' => $path,
                    'ok' => $response->successful(),
                    'status' => $response->status(),
                    'message' => $response->successful()
                        ? null
                        : 'HTTP '.$response->status().' — check the path and that the token has access.',
                ];
            } catch (\Throwable $e) {
                $results[] = [
                    'label' => $label,
                    'path' => $path,
                    'ok' => false,
                    'status' => null,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Field-by-field readout for one package: what we mapped, and which of the
     * DMS's own keys we never looked at.
     *
     * `unmapped_keys` is the useful half — a key sitting there unread is
     * usually the one that should have been in PACKAGE_FIELDS.
     */
    private function mappingReport(DmsPackageRecord $package): array
    {
        $mapped = [
            'package_number' => $package->packageNumber,
            'vendor_name' => $package->vendorName,
            'vendor_ref' => $package->vendorRef,
            'customer_name' => $package->customerName,
            'customer_phone' => $package->customerPhone,
            'customer_address' => $package->customerAddress,
            'branch' => $package->branch,
            'package_type' => $package->packageType,
            'status' => $package->status,
            'cod_amount' => $package->codAmount,
            'delivery_charge' => $package->deliveryCharge,
            'rider_name' => $package->riderName,
            'rider_ref' => $package->riderRef,
            'created_date' => $package->createdDate,
            'delivery_date' => $package->deliveryDate,
        ];

        $raw = $package->raw;
        $rawValues = array_map(
            fn ($v) => is_scalar($v) ? (string) $v : null,
            array_filter($raw, 'is_scalar'),
        );

        // A raw key counts as used when its value shows up on the record. Crude,
        // but it needs no coupling to the client's private key lists and it
        // catches the case that matters: a populated field nobody read.
        $usedValues = array_map(fn ($v) => (string) $v, array_filter($mapped, 'is_scalar'));

        $unmapped = [];
        foreach ($rawValues as $key => $value) {
            if ($value !== '' && ! in_array($value, $usedValues, true)) {
                $unmapped[$key] = $value;
            }
        }

        return [
            'mapped' => $mapped,
            'missing_fields' => array_keys(array_filter($mapped, fn ($v) => $v === null)),
            'unmapped_keys' => $unmapped,
            'raw_keys' => array_keys($raw),
        ];
    }

    /**
     * What this connection actually holds — everything, not the first match.
     *
     * Reporting only the API key hid the one fact a failed login turns on: a
     * config with both read as `api_key`, so "login was rejected" and "there is
     * no username to reject" were indistinguishable from the diagnostic that
     * exists to tell them apart. The scraper signs into a form and cannot use a
     * key at all, which makes the presence of a username the whole question.
     */
    private function credentialKind(DmsSyncConfig $config): string
    {
        $held = [];

        if (filled($config->getRawOriginal('dms_api_key'))) {
            $held[] = 'api_key';
        }

        // Both halves, or it cannot sign in. A password saved against a blank
        // username reported itself as a working login, which is exactly the
        // confusion that sends somebody re-typing a password that was fine.
        if (filled($config->getRawOriginal('dms_password')) && filled($config->dms_username)) {
            $held[] = 'username_password';
        } elseif (filled($config->getRawOriginal('dms_password'))) {
            $held[] = 'password_but_no_username';
        } elseif (filled($config->dms_username)) {
            // A username with no password is worth naming on its own: it looks
            // configured on the settings page and cannot log in.
            $held[] = 'username_only';
        }

        return $held === [] ? 'none' : implode(' + ', $held);
    }

    /**
     * Ask the DMS for its vendor list and create an account row for anything
     * new. Existing mappings and commission rates are preserved.
     */
    public function discoverVendors($companyId)
    {
        Company::findOrFail($companyId);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json(['message' => 'DMS sync is not configured for this company.'], 422);
        }

        if (! config('services.dms.live_sync')) {
            return response()->json([
                'message' => 'DMS live sync is switched off. Set DMS_LIVE_SYNC_ENABLED=true in the server .env.',
            ], 422);
        }

        // Same client the sync will use, chosen from this company's provider.
        $client = app(DmsClientFactory::class)->for($config);

        if (! $client instanceof DmsVendorClient) {
            return response()->json([
                'message' => 'The configured DMS driver cannot list vendors.',
            ], 422);
        }

        try {
            $result = (new DmsPackageSyncService($client))->discoverVendors($config);
        } catch (\Throwable $e) {
            // A DMS that is unreachable or misconfigured is the operator's
            // problem to fix, not a 500 — hand back the reason.
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result + [
            'vendors' => DmsVendorAccount::where('company_id', $companyId)->orderBy('vendor_name')->get(),
        ]);
    }
}
