<?php

namespace App\Services\Dms;

use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\DmsPackage;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\DmsVendorLedgerEntry;
use App\Models\Transaction;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The package-level half of a DMS sync: fetch every package, store it, roll the
 * delivered ones into each vendor's COD ledger, and — when the company has
 * opted in — post the resulting commission to the books.
 *
 * The DMS is read first, with no transaction open, and everything it returned is
 * then written in one transaction: see {@see self::sync()} for why that order
 * matters. {@see DmsSyncService} derives the aggregate rider reconciliation from
 * the same single fetch.
 *
 * ─── WHAT GETS POSTED, AND WHY NOT MORE ─────────────────────────────────────
 * COD principal is deliberately NOT posted as income. Cash collected on a
 * vendor's behalf is money we hold for them, not revenue — posting it would
 * inflate income by the full value of every parcel. It is tracked as a payable
 * on `dms_vendor_ledger_entries` instead, which is what a vendor statement and
 * a cashout settle against.
 *
 * What IS posted is our commission on that COD, which is genuine revenue, and
 * only for a vendor with a commission rate set. Posted transactions land as
 * `status = pending` with `source = dms_sync`, so an automated run never
 * silently approves money into the books.
 * ────────────────────────────────────────────────────────────────────────────
 */
class DmsPackageSyncService
{
    public function __construct(private readonly DmsVendorClient $client) {}

    /**
     * Reference numbers written during this run's posting phase, so anything
     * else the sync previously posted for the date can be recognised as stale.
     *
     * @var string[]
     */
    private array $postedReferences = [];

    /**
     * Fetch and persist a date's packages.
     *
     * The fetch stays outside the transaction. It walks the DMS panel page by
     * page for minutes, and the database hears nothing from us meanwhile, so
     * MySQL closes the idle connection. Between transactions Laravel reconnects
     * and nobody notices; inside one it cannot, because the transaction died
     * with the connection, and the run fails with "MySQL server has gone away"
     * having stored nothing. That is how the hourly runs failed on 22 Dec 2026.
     *
     * So do not wrap a call to this in a transaction: that puts it back.
     *
     * @return array{packages: DmsPackageRecord[], stored: int, cashouts: int, vendors: int, posted: int}
     */
    public function sync(DmsSyncConfig $config, string $date, ?string $syncLogId = null): array
    {
        $accounts = $this->vendorAccounts($config);
        $packages = $this->fetch($config, $date, $date, $accounts);

        return DB::transaction(fn () => $this->persist($config, $date, $packages, $accounts, $syncLogId));
    }

    /**
     * Write one date's packages, ledger and postings. All of it or none of it:
     * runs in the transaction {@see self::sync()} opens.
     *
     * @param  DmsPackageRecord[]  $packages
     * @param  DmsVendorAccount[]  $accounts
     * @return array{packages: DmsPackageRecord[], stored: int, cashouts: int, vendors: int, posted: int}
     */
    private function persist(DmsSyncConfig $config, string $date, array $packages, array $accounts, ?string $syncLogId): array
    {
        $stored = $this->storePackages($config, $packages, $accounts, $syncLogId);
        $ledger = $this->buildLedger($config, $date, $packages, $accounts);
        $posted = 0;
        if ($config->post_transactions) {
            $this->postedReferences = [];
            $posted = $this->postCommission($config, $ledger);

            // A vendor shop's books also carry the trade itself: the COD is its
            // sales revenue and the courier's charges are its cost of getting
            // goods to the customer. The courier posts neither — the cash it
            // holds isn't its money.
            //
            // ─── ONLY WHEN THE SHOP HAS NO BOOKS OF ITS OWN ─────────────────
            // A vendor running their own shop system already posts these sales
            // from their orders, in more detail than we will ever have — per
            // item, with tax and discounts. Posting them here as well gives that
            // business two sets of books and roughly double its revenue.
            //
            // `post_transactions` is the switch, and it defaults OFF on a
            // provisioned portal for exactly this reason. Turn it on only for a
            // vendor whose sole accounting is this portal.
            // ────────────────────────────────────────────────────────────────
            if ($config->isVendorSide()) {
                $posted += $this->postVendorTrade($config, $date, $packages, $accounts);
            }

            $this->pruneStalePostings($config, $date);
        }

        // Drafting cashouts only makes sense for the side that actually holds
        // the cash and pays it onward. And not beside COD Cashout's own reading of
        // the DMS invoices: a draft holds what was delivered that day, which its
        // invoice brings in again, so the vendor would be down for it twice.
        $drafted = ($config->sync_cod_cashouts && ! $config->isVendorSide()
            && ! CashoutInvoiceSetting::where('company_id', $config->company_id)->where('enabled', true)->exists())
            ? $this->draftCashouts($config, $date, $ledger)
            : 0;

        return [
            'packages' => $packages,
            'stored' => $stored,
            'cashouts' => $drafted,
            // Distinct vendors touched, not ledger rows written — a vendor with
            // both a COD and a commission entry is still one vendor.
            'vendors' => count(array_unique(array_map(
                fn (DmsVendorLedgerEntry $e) => $e->vendor_name,
                $ledger,
            ))),
            'posted' => $posted,
        ];
    }

    // ── Fetching ────────────────────────────────────────────────────────────

    /**
     * One call under the `master` mode, one per vendor under the other two.
     *
     * A vendor whose fetch fails does not abort the run — the rest of the
     * vendors still sync and the failure is re-thrown only when every vendor
     * failed, which means the credential or endpoint is wrong rather than one
     * vendor being misconfigured.
     *
     * @param  DmsVendorAccount[]  $accounts
     * @return DmsPackageRecord[]
     */
    private function fetch(DmsSyncConfig $config, string $from, string $to, array $accounts): array
    {
        if (! $config->fetchesPerVendor()) {
            // One credential still, but a shop knows which vendor it is — so
            // the panel can filter at the source instead of us fetching every
            // vendor's parcels and throwing all but ours away.
            return $this->scoped($config, $this->client->fetchPackages(
                $config, $from, $to, $config->scopingVendor(),
            ));
        }

        if ($accounts === []) {
            throw new RuntimeException(
                "DMS auth mode '{$config->authMode()}' fetches per vendor, but no vendor accounts are configured."
            );
        }

        $packages = [];
        $failures = [];

        foreach ($accounts as $account) {
            try {
                $packages = array_merge($packages, $this->client->fetchPackages($config, $from, $to, $account));
                $account->forceFill(['last_synced_at' => now()])->save();
            } catch (\Throwable $e) {
                $failures[] = "{$account->vendor_name}: {$e->getMessage()}";
            }
        }

        if (count($failures) === count($accounts)) {
            throw new RuntimeException('Every DMS vendor fetch failed. '.implode(' | ', $failures));
        }

        return $packages;
    }

    /**
     * Drop the rows that belong to somebody else.
     *
     * The clients scope a fetch only through their `if ($vendor)` filter, and
     * `master` passes no vendor — so a vendor-side connection on one credential
     * took delivery of the entire Deliveries report. Applied here rather than
     * inside a client because whose books these are is the same question
     * whatever transport read the rows, and both clients had the same hole.
     *
     * A courier stays unrestricted, as it should be: every row on that report
     * is its business.
     *
     * Rows that arrived and matched nothing are an error rather than an empty
     * day. It means this shop is named differently in the DMS than it is here,
     * and both silent alternatives — booking none of them, or booking all of
     * them — are wrong in a way nobody would notice until month end.
     *
     * @param  DmsPackageRecord[]  $packages
     * @return DmsPackageRecord[]
     */
    private function scoped(DmsSyncConfig $config, array $packages): array
    {
        $own = $config->ownVendorNames();

        if ($own === null || $packages === []) {
            return $packages;
        }

        $mine = array_values(array_filter(
            $packages,
            fn (DmsPackageRecord $p) => in_array(VendorName::key($p->vendorName), $own, true),
        ));

        if ($mine === []) {
            $seen = collect($packages)->pluck('vendorName')->filter()->unique()->take(5)->implode(', ');

            throw new RuntimeException(
                'The DMS returned '.count($packages).' package(s) and none of them are this company\'s, '
                    .'so nothing was booked. Known here as: '.implode(', ', $own).'. '
                    .'The DMS called them: '.$seen.'. Correct the vendor name on the DMS vendor '
                    .'account so the fetch can be scoped to this shop.'
            );
        }

        return $mine;
    }

    /** @return DmsVendorAccount[] keyed by nothing in particular — order is the fetch order. */
    /**
     * Re-fetch the parcels that have not finished moving yet.
     *
     * `sync()` works one date at a time, which is right for the day's figures:
     * it rewrites that date's ledger and posts against it. But a parcel booked
     * on Sunday and still in transit on Wednesday belongs to no day being
     * synced, so its status froze at whatever it was when its own date last
     * ran — and "ongoing" and "COD not settled yet" are precisely the parcels
     * that live across dates.
     *
     * So this fetches a window and stores what comes back, and does no more
     * than that: no ledger, no posting. Those are per-date and settled money;
     * re-deriving them from a rolling window would post the same COD twice.
     * Storage is keyed on the package number, so a parcel that has moved gets
     * its new status and a parcel that has not is written back unchanged.
     *
     * @return array{packages: int, from: string, to: string}
     */
    public function refreshOpen(DmsSyncConfig $config, string $from, string $to, ?string $syncLogId = null): array
    {
        $accounts = $this->vendorAccounts($config);
        $packages = $this->fetch($config, $from, $to, $accounts);

        return [
            'packages' => $this->storePackages($config, $packages, $accounts, $syncLogId),
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * One past day, as stored here against what the DMS says now.
     *
     * "Stored" is the day's COD rows on the vendor ledger, because those are
     * what a vendor's balance adds up.
     *
     * With $write false nothing is saved. With it true, the day's parcels and
     * the vendor COD rows built from them are written, and nothing else: no
     * income, no cashout drafts, whatever the company's DMS settings say, and
     * no message to a vendor's own shop about a parcel delivered weeks ago.
     *
     * Two days are left alone even then. One whose DMS total is lower than
     * what is stored, because a catch-up exists to add what was missed and a
     * lower figure is a question for a person. And one whose rows are already
     * tied to an entry in the books, because rewriting them would cut that tie.
     *
     * @return array{date: string, stored_parcels: int, stored_cod: float, dms_parcels: int, dms_cod: float, vendors: int, outcome: string}
     */
    public function catchUpDay(DmsSyncConfig $config, string $date, bool $write = false): array
    {
        $accounts = $this->vendorAccounts($config);
        $packages = $this->fetch($config, $date, $date, $accounts);
        $dms = $this->deliveredByVendor($packages, $date);

        // Read after the DMS, not before: the DMS takes minutes to answer.
        $ledger = DmsVendorLedgerEntry::where('company_id', $config->company_id)
            ->whereDateOn('date', $date)
            ->where('source', 'dms_sync');
        $collected = (clone $ledger)->where('entry_type', DmsVendorLedgerEntry::TYPE_COD_COLLECTED);

        $day = [
            'date' => $date,
            'stored_parcels' => (int) (clone $collected)->sum('package_count'),
            'stored_cod' => round((float) (clone $collected)->sum('amount'), 2),
            'dms_parcels' => array_sum(array_column($dms, 'count')),
            'dms_cod' => round(array_sum(array_column($dms, 'total')), 2),
            'vendors' => count($dms),
        ];

        $outcome = match (true) {
            (clone $ledger)->whereNotNull('transaction_id')->exists() => 'in the books, left alone',
            $day['dms_parcels'] < $day['stored_parcels'],
            $day['dms_cod'] < $day['stored_cod'] - 0.01 => 'lower in the DMS, left alone',
            $day['dms_parcels'] === $day['stored_parcels']
                && abs($day['dms_cod'] - $day['stored_cod']) < 0.01 => 'same',
            default => $write ? 'saved' : 'would add',
        };

        if ($outcome === 'saved') {
            DB::transaction(function () use ($config, $date, $packages, $accounts) {
                DmsPackage::withoutEvents(fn () => $this->storePackages($config, $packages, $accounts, null, keepRiders: true));
                $this->buildLedger($config, $date, $packages, $accounts);
            });
        }

        return $day + ['outcome' => $outcome];
    }

    /**
     * What was delivered on a date, per vendor.
     *
     * @param  DmsPackageRecord[]  $packages
     * @return array<string, array{name: string, total: float, count: int}>
     */
    private function deliveredByVendor(array $packages, string $date): array
    {
        $totals = [];
        foreach ($packages as $package) {
            if (! $package->isDelivered() || $package->deliveryDate !== $date) {
                continue;
            }
            $key = $this->key($package->vendorName);
            $totals[$key] ??= ['name' => $package->vendorName, 'total' => 0.0, 'count' => 0];
            $totals[$key]['total'] += $package->codAmount;
            $totals[$key]['count']++;
        }

        return $totals;
    }

    private function vendorAccounts(DmsSyncConfig $config): array
    {
        return $config->vendorAccounts()->where('is_active', true)->get()->all();
    }

    // ── Persistence ─────────────────────────────────────────────────────────

    /**
     * Upsert on (company_id, package_number) so a package that moves from
     * "Ready to Dispatch" to "Delivered" between two runs updates in place
     * rather than duplicating.
     *
     * @param  DmsPackageRecord[]  $packages
     * @param  DmsVendorAccount[]  $accounts
     * @param  bool  $keepRiders  leave a stored rider alone when the DMS row
     *                            names none. For a past day only: today's is
     *                            filled again within the hour by the rider sync.
     */
    private function storePackages(DmsSyncConfig $config, array $packages, array $accounts, ?string $syncLogId, bool $keepRiders = false): int
    {
        $byRef = [];
        $byName = [];
        foreach ($accounts as $account) {
            $byRef[$account->dms_vendor_ref] = $account->id;
            $byName[$this->key($account->vendor_name)] = $account->id;
        }

        $stored = 0;
        foreach ($packages as $package) {
            $accountId = $byRef[$package->vendorRef ?? ''] ?? $byName[$this->key($package->vendorName)] ?? null;

            $values = [
                'sync_log_id' => $syncLogId,
                'order_ref' => $package->orderRef,
                'vendor_name' => $package->vendorName,
                'vendor_ref' => $package->vendorRef,
                'dms_vendor_account_id' => $accountId,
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
                'raw' => $package->raw,
            ];

            // A read over a range knows a parcel was delivered but not when.
            // Writing that as null wiped the date the day's own sync had
            // stored, so a past day's parcels dropped off its list within the
            // hour. Not knowing the date is no reason to forget it.
            if ($package->deliveryDate === null && $package->isDelivered()) {
                unset($values['delivery_date']);
            }

            if ($keepRiders && $package->riderName === null) {
                unset($values['rider_name'], $values['rider_ref']);
            }

            DmsPackage::updateOrCreate(
                [
                    'company_id' => $config->company_id,
                    'package_number' => $package->packageNumber,
                ],
                $values,
            );
            $stored++;
        }

        return $stored;
    }

    // ── Vendor COD ledger ───────────────────────────────────────────────────

    /**
     * One `cod_collected` entry per vendor per date, plus a `commission` entry
     * where a rate is set.
     *
     * Only delivered packages count — an undelivered parcel's COD has not been
     * collected, so we owe the vendor nothing for it yet.
     *
     * Entries are written by `dedupe_key`, so re-running a date rewrites that
     * date's entries instead of double-counting them. A vendor whose packages
     * all disappear from a re-fetch has its stale entries removed for the date.
     *
     * @param  DmsPackageRecord[]  $packages
     * @param  DmsVendorAccount[]  $accounts
     * @return DmsVendorLedgerEntry[]
     */
    private function buildLedger(DmsSyncConfig $config, string $date, array $packages, array $accounts): array
    {
        $accountByName = [];
        foreach ($accounts as $account) {
            $accountByName[$this->key($account->vendor_name)] = $account;
        }

        $totals = $this->deliveredByVendor($packages, $date);

        // Anything previously recorded for this date that the re-fetch no
        // longer supports. Cashouts and manual adjustments are left alone —
        // they are not ours to rewrite.
        DmsVendorLedgerEntry::where('company_id', $config->company_id)
            ->whereDateOn('date', $date)
            ->where('source', 'dms_sync')
            ->delete();

        $entries = [];
        foreach ($totals as $key => $row) {
            $account = $accountByName[$key] ?? null;

            $entries[] = DmsVendorLedgerEntry::create([
                'company_id' => $config->company_id,
                'dms_vendor_account_id' => $account?->id,
                'vendor_name' => $row['name'],
                'date' => $date,
                'entry_type' => DmsVendorLedgerEntry::TYPE_COD_COLLECTED,
                'amount' => round($row['total'], 2),
                'package_count' => $row['count'],
                'source' => 'dms_sync',
                'description' => "{$row['count']} package(s) delivered",
                'dedupe_key' => "dms_sync:{$date}:{$key}:".DmsVendorLedgerEntry::TYPE_COD_COLLECTED,
            ]);

            $commission = $account?->commissionOn($row['total']);
            if ($commission !== null && abs($commission) >= 0.01) {
                $entries[] = DmsVendorLedgerEntry::create([
                    'company_id' => $config->company_id,
                    'dms_vendor_account_id' => $account->id,
                    'vendor_name' => $row['name'],
                    'date' => $date,
                    'entry_type' => DmsVendorLedgerEntry::TYPE_COMMISSION,
                    // Negative: our cut reduces what we owe the vendor.
                    'amount' => -$commission,
                    'package_count' => $row['count'],
                    'source' => 'dms_sync',
                    'description' => 'Commission at '.rtrim(rtrim(number_format((float) $account->commission_rate * 100, 2), '0'), '.').'%',
                    'dedupe_key' => "dms_sync:{$date}:{$key}:".DmsVendorLedgerEntry::TYPE_COMMISSION,
                ]);
            }
        }

        return $entries;
    }

    // ── Posting ─────────────────────────────────────────────────────────────

    /**
     * Post each commission entry as a pending transaction and link it back to
     * the ledger row.
     *
     * Income or expense depending on which side of the delivery this company
     * sits: the courier earns the commission, the vendor shop pays it. Same
     * ledger row, opposite sign in the books.
     *
     * `reference_no` carries the ledger dedupe key, so a re-run that rewrote
     * the ledger replaces the matching transaction rather than adding a second.
     *
     * @param  DmsVendorLedgerEntry[]  $entries
     */
    private function postCommission(DmsSyncConfig $config, array $entries): int
    {
        $createdBy = $config->company?->created_by_id;

        // Every transaction needs an author and the column is not nullable, so
        // a company with no owner on record can't post. Silently skipping is
        // better than failing the whole sync over the accounting half.
        if (! $createdBy) {
            return 0;
        }

        $posted = 0;
        foreach ($entries as $entry) {
            if ($entry->entry_type !== DmsVendorLedgerEntry::TYPE_COMMISSION) {
                continue;
            }

            $this->postedReferences[] = $entry->dedupe_key;

            $transaction = Transaction::updateOrCreate(
                [
                    'company_id' => $config->company_id,
                    'reference_no' => $entry->dedupe_key,
                ],
                [
                    'type' => $config->commissionTransactionType(),
                    // The ledger stores commission negatively (it reduces the
                    // outstanding balance); as a transaction it is positive
                    // whichever side books it.
                    'amount' => abs((float) $entry->amount),
                    'category_id' => $config->cod_category_id,
                    'particulars' => $config->isVendorSide()
                        ? "Courier commission — {$entry->package_count} pkg delivered"
                        : "DMS commission — {$entry->vendor_name} ({$entry->package_count} pkg)",
                    'date' => $entry->date,
                    'payment_method' => $config->codPaymentMethod(),
                    'created_by_id' => $createdBy,
                    'source' => 'dms_sync',
                    'status' => 'pending',
                    'vendor_id' => $entry->vendorAccount?->vendor_id,
                ],
            );

            $entry->forceFill(['transaction_id' => $transaction->id])->save();
            $posted++;
        }

        return $posted;
    }

    /**
     * Remove postings this sync made for the date that it no longer stands
     * behind — a commission whose rate was cleared, or a vendor whose parcels
     * vanished from a re-fetch.
     *
     * Without this, clearing a commission rate leaves its expense sitting in
     * the books forever: the ledger entry disappears on the next sync, but the
     * transaction it created has nothing left to delete it.
     *
     * Only `pending` rows are removed. Once somebody has approved a figure it
     * is theirs, and an automated job reversing an approved posting behind
     * their back would be worse than a stale one.
     */
    private function pruneStalePostings(DmsSyncConfig $config, string $date): void
    {
        Transaction::where('company_id', $config->company_id)
            ->where('source', 'dms_sync')
            ->where('status', 'pending')
            ->whereDateOn('date', $date)
            ->when(
                $this->postedReferences !== [],
                fn ($q) => $q->whereNotIn('reference_no', $this->postedReferences),
            )
            ->delete();
    }

    // ── Vendor-side trade postings ──────────────────────────────────────────

    /**
     * Post a vendor shop's side of the day's deliveries: COD collected as
     * sales income, the courier's delivery charges as an expense.
     *
     * Only delivered packages count — an undelivered parcel is not a sale yet,
     * and nobody has been charged to carry it to a doorstep it never reached.
     *
     * NOTE ON DOUBLE COUNTING: the courier's fee can reach the books two ways —
     * as `delivery_charge` on each package, or as a commission rate on the
     * vendor account (which {@see postCommission} already posts as an expense
     * on this side). Set one or the other, not both. The two are summed
     * separately and neither knows about the other.
     *
     * @param  DmsPackageRecord[]  $packages
     * @param  DmsVendorAccount[]  $accounts
     */
    private function postVendorTrade(DmsSyncConfig $config, string $date, array $packages, array $accounts): int
    {
        $createdBy = $config->company?->created_by_id;

        if (! $createdBy) {
            return 0;
        }

        $sales = 0.0;
        $charges = 0.0;
        $count = 0;

        foreach ($packages as $package) {
            if (! $package->isDelivered() || $package->deliveryDate !== $date) {
                continue;
            }
            $sales += $package->codAmount;
            $charges += $package->deliveryCharge ?? 0.0;
            $count++;
        }

        if ($count === 0) {
            return 0;
        }

        // This side of the integration is the shop itself, so there is one
        // vendor account at most and it carries the mapping onto the books.
        $vendorId = ($accounts[0] ?? null)?->vendor_id;

        $posted = 0;

        if ($sales > 0) {
            $this->postTransaction($config, [
                'reference_no' => "dms_sales:{$date}",
                'type' => 'income',
                'amount' => round($sales, 2),
                'category_id' => $config->cod_category_id,
                'particulars' => "COD sales — {$count} package(s) delivered",
                'date' => $date,
                'created_by_id' => $createdBy,
                'vendor_id' => $vendorId,
            ]);
            $posted++;
        }

        if ($charges > 0) {
            $this->postTransaction($config, [
                'reference_no' => "dms_delivery_charges:{$date}",
                'type' => 'expense',
                'amount' => round($charges, 2),
                // Falls back to the income category only so a half-configured
                // company still posts something traceable rather than silently
                // dropping the expense.
                'category_id' => $config->charge_category_id ?: $config->cod_category_id,
                'particulars' => "Courier delivery charges — {$count} package(s)",
                'date' => $date,
                'created_by_id' => $createdBy,
                'vendor_id' => $vendorId,
            ]);
            $posted++;
        }

        return $posted;
    }

    /**
     * Write one automated transaction, keyed on its reference so a re-sync
     * replaces it instead of adding a second.
     *
     * Always lands `pending` with `source = dms_sync`: an unattended job must
     * never approve money into the books.
     */
    private function postTransaction(DmsSyncConfig $config, array $attributes): Transaction
    {
        $reference = $attributes['reference_no'];
        unset($attributes['reference_no']);

        $this->postedReferences[] = $reference;

        return Transaction::updateOrCreate(
            [
                'company_id' => $config->company_id,
                'reference_no' => $reference,
            ],
            $attributes + [
                // Where the money actually sits. A vendor's COD is usually
                // settled by bank transfer from the courier, not cash in its
                // till, so this is the vendor's setting rather than a guess.
                'payment_method' => $config->codPaymentMethod(),
                'source' => 'dms_sync',
                'status' => 'pending',
            ],
        );
    }

    // ── COD cashout drafts ──────────────────────────────────────────────────

    /**
     * Keep a pending `cod_cashouts` row per vendor per date, carrying the COD
     * the DMS says was collected and the commission we take on it.
     *
     * The sync fills in only what it knows — collected and commission. What was
     * actually paid out, by which method, and whether the settlement is done
     * stay a human decision, so `cashout_amount`, `total_cod_payment` and
     * `status` are left for an operator.
     *
     * Rows are matched on a reference derived from the date and vendor, so a
     * re-sync updates rather than duplicates. Crucially, a row that is no longer
     * `pending` is never touched again: once somebody has completed or
     * cancelled a settlement, the sync has no business rewriting it.
     *
     * @param  DmsVendorLedgerEntry[]  $entries
     */
    private function draftCashouts(DmsSyncConfig $config, string $date, array $entries): int
    {
        $createdBy = $config->company?->created_by_id;

        // `created_by` is not nullable and an automated run has no author, so a
        // company with no owner on record simply doesn't get drafts.
        if (! $createdBy) {
            return 0;
        }

        // Collapse the ledger back to one figure pair per vendor.
        $byVendor = [];
        foreach ($entries as $entry) {
            $key = $this->key($entry->vendor_name);
            $byVendor[$key] ??= ['name' => $entry->vendor_name, 'collected' => 0.0, 'commission' => 0.0, 'packages' => 0];

            if ($entry->entry_type === DmsVendorLedgerEntry::TYPE_COD_COLLECTED) {
                $byVendor[$key]['collected'] += (float) $entry->amount;
                $byVendor[$key]['packages'] += $entry->package_count;
            } elseif ($entry->entry_type === DmsVendorLedgerEntry::TYPE_COMMISSION) {
                // Stored negative on the ledger; a cashout records it as a
                // positive deduction.
                $byVendor[$key]['commission'] += abs((float) $entry->amount);
            }
        }

        $drafted = 0;
        foreach ($byVendor as $key => $row) {
            if ($row['collected'] <= 0) {
                continue;
            }

            $reference = "DMS-{$date}-{$key}";

            $existing = CodCashout::where('company_id', $config->company_id)
                ->where('reference_no', $reference)
                ->first();

            // Hands off anything an operator has already settled or cancelled.
            if ($existing && $existing->status !== 'pending') {
                continue;
            }

            $account = DmsVendorAccount::where('company_id', $config->company_id)
                ->whereRaw('LOWER(vendor_name) = ?', [$key])
                ->first();

            CodCashout::updateOrCreate(
                [
                    'company_id' => $config->company_id,
                    'reference_no' => $reference,
                ],
                [
                    'vendor_name' => $account?->settlementName() ?? $row['name'],
                    'date' => $date,
                    'collection_amount' => round($row['collected'], 2),
                    'commission' => round($row['commission'], 2),
                    'status' => 'pending',
                    'description' => "Drafted from DMS sync · {$row['packages']} package(s) delivered",
                    'created_by' => $createdBy,
                ],
            );
            $drafted++;
        }

        return $drafted;
    }

    // ── Vendor discovery ────────────────────────────────────────────────────

    /**
     * Pull the DMS's vendor list and create an account row for each one we
     * don't have yet. Existing rows keep their mapping and commission rate —
     * only the name is refreshed, since that is the DMS's to own.
     *
     * A shop gets one row: its own. See {@see onlyThisShop}.
     *
     * @return array{created: int, updated: int}
     */
    public function discoverVendors(DmsSyncConfig $config): array
    {
        $created = 0;
        $updated = 0;

        $vendors = $this->client->fetchVendors($config);

        if ($config->isVendorSide()) {
            $vendors = $this->onlyThisShop($config, $vendors);
        }

        DB::transaction(function () use ($config, $vendors, &$created, &$updated) {
            $existing = DmsVendorAccount::where('config_id', $config->id)->get();

            foreach ($vendors as $vendor) {
                /*
                 * Matched on the name as well as the reference, because the
                 * reference changed under us. Discovery used to store the
                 * vendor's name in `dms_vendor_ref`, having nothing better;
                 * it stores the panel's numeric id now. Keyed on the reference
                 * alone, every vendor already known would be created a second
                 * time — the same shop twice, once with a name for an id.
                 */
                $account = $existing->first(fn (DmsVendorAccount $a) => $a->dms_vendor_ref === $vendor->ref)
                    ?? $existing->first(fn (DmsVendorAccount $a) => VendorName::same($a->vendor_name, $vendor->name)
                        || VendorName::same($a->cashout_vendor_name, $vendor->name));

                if ($account === null) {
                    $account = new DmsVendorAccount(['config_id' => $config->id]);
                    $existing->push($account);
                    $created++;
                } else {
                    $updated++;
                }

                $account->fill([
                    'company_id' => $config->company_id,
                    'config_id' => $config->id,
                    'dms_vendor_ref' => $vendor->ref,
                    'vendor_name' => $vendor->name,
                ]);

                if (! $account->exists) {
                    $account->is_active = $vendor->isActive;
                }

                // Kept when the DMS doesn't say: a list without phones is not a
                // vendor without one.
                if ($phone = PhoneNormalizer::canonical($vendor->phone)) {
                    $account->phone = $phone;
                }

                $account->save();
            }
        });

        return ['created' => $created, 'updated' => $updated];
    }

    /**
     * The one entry in the courier's vendor list that is this shop.
     *
     * A vendor-side connection is one vendor — itself. The list it is reading
     * is the courier's, and every other name on it is a competitor's. Importing
     * all of them was doing two kinds of damage at once.
     *
     * It broke scoping: `scopingVendor()` wants a single identity to hand the
     * panel's `vendor=` filter, and 43 accounts is no identity at all, so the
     * fetch fell back to asking for every vendor's parcels — which is exactly
     * what "it can see 62 packages belonging to other vendors" was reporting.
     *
     * And it would have broken the books: `ownVendorNames()` reads those rows
     * to decide which parcels are this company's, so a shop holding 43 vendor
     * accounts would book 43 vendors' COD as its own receivable.
     *
     * Matched against what we already call ourselves, and against the company's
     * own name. No match means the shop is not in the list under any name we
     * know, and inventing one would attach a competitor's parcels to these
     * books — so nothing is imported and the operator maps it by hand.
     *
     * @param  DmsVendorRecord[]  $vendors
     * @return DmsVendorRecord[]
     */
    private function onlyThisShop(DmsSyncConfig $config, array $vendors): array
    {
        $names = DmsVendorAccount::where('config_id', $config->id)
            ->get(['vendor_name', 'cashout_vendor_name'])
            ->flatMap(fn (DmsVendorAccount $a) => [$a->vendor_name, $a->cashout_vendor_name])
            ->push($config->company?->name)
            ->filter(fn ($n) => filled($n))
            ->map(fn ($n) => VendorName::key($n))
            ->unique()
            ->all();

        return array_values(array_filter(
            $vendors,
            fn (DmsVendorRecord $v) => in_array(VendorName::key($v->name), $names, true),
        ));
    }

    /** @see VendorName — the courier writes its branch into the name. */
    private function key(?string $name): string
    {
        return VendorName::key($name);
    }
}
