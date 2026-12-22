<?php

namespace App\Services\Ncm;

use App\Models\CodCashout;
use App\Models\NcmBalanceLink;
use App\Models\NcmCodTransfer;
use App\Models\NcmCodTransferLine;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Models\NcmSyncLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates an NCM pull for one company + date range:
 *   fetch vendor orders  →  upsert as ncm_orders  →  classify each into a
 *   payment bucket  →  reconcile released COD against the company's COD
 *   cashouts  →  finalise the sync log.
 *
 * Read-only with respect to NCM and to the books: nothing here posts a
 * transaction or moves a balance. It produces the picture — what NCM still
 * owes, what it has released, and where a released batch disagrees with the
 * cashout recorded for it — and leaves the posting decision to a human.
 */
class NcmSyncService
{
    /** Amounts within this tolerance count as a match. */
    private const TOLERANCE = 1.00;

    public function __construct(private readonly NcmClient $client) {}

    public function sync(NcmConfig $config, string $from, string $to, string $syncType = 'manual'): NcmSyncLog
    {
        $log = NcmSyncLog::create([
            'config_id' => $config->id,
            'sync_type' => $syncType,
            'status' => 'running',
            'from_date' => $from,
            'to_date' => $to,
            'started_at' => now(),
        ]);

        try {
            $records = $this->client->fetchOrders($config, $from, $to);

            DB::transaction(function () use ($config, $records, $log) {
                $created = 0;
                $updated = 0;

                foreach ($records as $record) {
                    $existing = NcmOrder::where('company_id', $config->company_id)
                        ->where('ncm_order_id', $record->orderId)
                        ->first();

                    $attributes = [
                        'sync_log_id' => $log->id,
                        'vendor_order_ref' => $record->vendorRef,
                        'customer_name' => $record->customerName,
                        'customer_phone' => $record->customerPhone,
                        'customer_address' => $record->customerAddress,
                        'pickup_branch' => $record->pickupBranch,
                        'destination_branch' => $record->destinationBranch,
                        'cod_amount' => $record->codAmount,
                        'delivery_charge' => $record->deliveryCharge,
                        'other_charges' => $record->otherCharges,
                        'payable_amount' => $record->payableAmount(),
                        'ncm_status' => $record->status,
                        'payment_bucket' => $this->bucketFor($record->orderId, $record->status, $config->statusMap()),
                        'order_date' => $record->orderDate,
                        'delivered_at' => $record->deliveredAt,
                        'released_at' => $record->releasedAt,
                        'raw' => $record->raw,
                    ];

                    if ($existing) {
                        // Re-running a range is idempotent: the row is refreshed
                        // in place, keeping whatever cashout it was matched to.
                        $existing->update($attributes);
                        $updated++;
                    } else {
                        NcmOrder::create($attributes + [
                            'company_id' => $config->company_id,
                            'ncm_order_id' => $record->orderId,
                        ]);
                        $created++;
                    }
                }

                $matched = $this->reconcile($config->company_id);

                $log->update([
                    'status' => 'completed',
                    'fetched_count' => count($records),
                    'created_count' => $created,
                    'updated_count' => $updated,
                    'matched_count' => $matched,
                    'completed_at' => now(),
                ]);
            });

            $config->update(['last_sync_at' => now()]);
        } catch (\Throwable $e) {
            $log->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);
        }

        return $log->fresh();
    }

    /**
     * Refresh orders we already hold, one id at a time.
     *
     * NCM has no list endpoint, so this is what "Sync now" can actually do:
     * re-read each known order through /api/v1/order?id= and update its status,
     * amounts and settlement dates. It mirrors how NCM's own client works —
     * their scheduler walks "linked orders" in batches of ids it already knows.
     *
     * Orders arrive in the first place from the webhook; this fills in the
     * detail a status callback doesn't carry, and catches anything a missed
     * callback left stale.
     *
     * @return array{checked:int,updated:int,missing:int,failed:int}
     */
    public function refreshKnownOrders(NcmConfig $config, int $limit = 100, string $syncType = 'refresh'): NcmSyncLog
    {
        $counts = ['checked' => 0, 'updated' => 0, 'missing' => 0, 'failed' => 0];

        // Written even when there is nothing to do. The page renders this list,
        // so a run that leaves no trace lets an older failure sit at the top
        // looking like the current state.
        $log = NcmSyncLog::create([
            'config_id' => $config->id,
            'sync_type' => $syncType,
            'status' => 'running',
            'started_at' => now(),
        ]);

        $orders = NcmOrder::where('company_id', $config->company_id)
            // Settled orders don't change again, so spend the budget on the
            // ones that still can.
            ->whereNotIn('payment_bucket', [NcmOrder::BUCKET_RELEASED, NcmOrder::BUCKET_CANCELLED])
            ->orderBy('updated_at')
            ->limit($limit)
            ->get();

        foreach ($orders as $order) {
            $counts['checked']++;

            try {
                $record = $this->client->fetchOrder($config, $order->ncm_order_id);
            } catch (\Throwable $e) {
                // One bad id must not stop the batch.
                $counts['failed']++;
                Log::warning('NCM order refresh failed', [
                    'company_id' => $config->company_id,
                    'ncm_order_id' => $order->ncm_order_id,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if (! $record) {
                $counts['missing']++;

                continue;
            }

            $order->update([
                'vendor_order_ref' => $record->vendorRef ?? $order->vendor_order_ref,
                'customer_name' => $record->customerName ?? $order->customer_name,
                'customer_phone' => $record->customerPhone ?? $order->customer_phone,
                'customer_address' => $record->customerAddress ?? $order->customer_address,
                'pickup_branch' => $record->pickupBranch ?? $order->pickup_branch,
                'destination_branch' => $record->destinationBranch ?? $order->destination_branch,
                'cod_amount' => $record->codAmount,
                'delivery_charge' => $record->deliveryCharge,
                'other_charges' => $record->otherCharges,
                'payable_amount' => $record->payableAmount(),
                'ncm_status' => $record->status ?? $order->ncm_status,
                'payment_bucket' => $this->bucketFor($order->ncm_order_id, $record->status ?? $order->ncm_status, $config->statusMap()),
                'order_date' => $record->orderDate ?? $order->order_date,
                // Settlement dates are stamped once — reconciliation matches on
                // them, so a later read must not move them.
                'delivered_at' => $order->delivered_at ?? $record->deliveredAt,
                'released_at' => $order->released_at ?? $record->releasedAt,
                'raw' => $record->raw,
            ]);

            $counts['updated']++;
        }

        $failed = $counts['checked'] > 0 && $counts['failed'] === $counts['checked'];

        // "Last sync" reads from the config, not the log, so a run that never
        // stamps it leaves the settings panel saying "Never" no matter how many
        // times it succeeded.
        if (! $failed) {
            $config->forceFill(['last_sync_at' => now()])->save();
        }

        $log->update([
            // A batch where every lookup failed is a failure; partial trouble is
            // recorded in the counts rather than failing the whole run.
            'status' => $failed ? 'failed' : 'completed',
            'fetched_count' => $counts['checked'],
            'updated_count' => $counts['updated'],
            'error_message' => $counts['failed'] > 0
                ? "{$counts['failed']} of {$counts['checked']} order lookup(s) failed; see logs."
                : null,
            'completed_at' => now(),
        ]);

        return $log->refresh();
    }

    /**
     * Map NCM's free-text delivery status onto a payment bucket.
     *
     * Substring match, case-insensitive, first bucket in the map wins — so
     * "Returned to vendor - payment released" classifies as cancelled, which is
     * the conservative reading (it is not money NCM owes on that order).
     *
     * @param  array<string, string[]>  $map
     */
    public function classify(?string $status, array $map): string
    {
        $needle = strtolower(trim((string) $status));
        if ($needle === '') {
            return NcmOrder::BUCKET_UNKNOWN;
        }

        if (in_array($needle, NcmConfig::STILL_WITH_NCM, true)) {
            return NcmOrder::BUCKET_IN_TRANSIT;
        }

        foreach ($map as $bucket => $keywords) {
            foreach ((array) $keywords as $keyword) {
                $keyword = strtolower(trim((string) $keyword));
                if ($keyword !== '' && str_contains($needle, $keyword)) {
                    return $bucket;
                }
            }
        }

        return NcmOrder::BUCKET_UNKNOWN;
    }

    /**
     * The bucket for one order. A number ending in "-RTV" is a parcel on its
     * way back, so its "Delivered" means back with the vendor: no COD was
     * collected and none is owed.
     *
     * @param  array<string, string[]>  $map
     */
    public function bucketFor(string $orderId, ?string $status, array $map): string
    {
        $bucket = $this->classify($status, $map);

        return $bucket === NcmOrder::BUCKET_COD_PENDING && self::isReturn($orderId)
            ? NcmOrder::BUCKET_CANCELLED
            : $bucket;
    }

    private static function isReturn(string $orderId): bool
    {
        return (bool) preg_match('/-RTV$/i', $orderId);
    }

    /** After this many failures in a row NCM is not answering: stop asking. */
    private const RECHECK_GIVE_UP = 3;

    /** An order is looked up once in this many hours, not on every run. */
    private const RECHECK_EVERY_HOURS = 3;

    /** Rows whose parcel is carried by its other number, so counted nowhere. */
    private const MOVED_TO_RETURN = 'Moved to return number';

    private const RETURN_STOPPED = 'Return stopped';

    /**
     * Ask NCM about orders held as in transit that its list no longer shows.
     *
     * The hourly pull only updates what is in the list, and an order can leave
     * it without a last word: a cancelled order is dropped, a return moves it
     * to a new number, and after the look-back window it is not asked for at
     * all. Each of those kept its last status for good. On the live account
     * that was 1,090 of 1,629 orders "in transit" on 22 Dec 2026.
     *
     * Every order is looked up; none is closed for being missing. So a pull
     * that was cut short changes nothing here.
     *
     * Bounded per run and longest-unread first, so a backlog is walked over a
     * few hours and orders that really are slow take their turn.
     *
     * @param  string  $syncLogId  the pull just finished; what it saw is left alone
     * @return array{checked:int, settled:int, failed:int}
     */
    public function recheckLeftBehind(NcmConfig $config, string $syncLogId, ?int $limit = null): array
    {
        $counts = ['checked' => 0, 'settled' => 0, 'failed' => 0];

        if (! $this->client instanceof PortalNcmClient) {
            return $counts;
        }

        $orders = NcmOrder::where('company_id', $config->company_id)
            ->where('payment_bucket', NcmOrder::BUCKET_IN_TRANSIT)
            ->where(fn ($q) => $q->whereNull('sync_log_id')->orWhere('sync_log_id', '!=', $syncLogId))
            ->where('updated_at', '<=', now()->subHours(self::RECHECK_EVERY_HOURS))
            ->orderBy('updated_at')
            ->limit($limit ?? max(0, (int) config('services.ncm.recheck_per_run', 150)))
            ->get();

        $inARow = 0;

        foreach ($orders as $order) {
            if ($counts['checked'] > 0) {
                usleep(max(0, (int) config('services.ncm.pause_ms')) * 1000);
            }
            $counts['checked']++;

            try {
                $found = $this->client->fetchOrderState($config, $order->ncm_order_id);
                $inARow = 0;
            } catch (\Throwable $e) {
                $counts['failed']++;
                // To the back of the line, or a few pages that can never be
                // read would hold up every order behind them.
                $order->forceFill(['updated_at' => now()])->save();
                Log::warning('NCM order could not be rechecked', [
                    'company_id' => $config->company_id,
                    'ncm_order_id' => $order->ncm_order_id,
                    'error' => $e->getMessage(),
                ]);

                if (++$inARow >= self::RECHECK_GIVE_UP) {
                    break;
                }

                continue;
            }

            $change = $found === null ? [] : $this->settle($order, $found, $config->statusMap());

            // Stamped even when nothing changed, or the same orders would be
            // first in line on every run.
            $order->forceFill($change + ['updated_at' => now()])->save();

            if ($order->payment_bucket !== NcmOrder::BUCKET_IN_TRANSIT) {
                $counts['settled']++;
            }
        }

        return $counts;
    }

    /**
     * What NCM's page for an order means for the row held here.
     *
     * One parcel can have two rows, the plain number and the "-RTV" one, and
     * only one of them may count. Anything not recognised changes nothing.
     *
     * @param  array{state:string, status:?string}  $found
     * @param  array<string, string[]>  $map
     * @return array<string, mixed>
     */
    private function settle(NcmOrder $order, array $found, array $map): array
    {
        $closed = fn (string $status) => [
            'ncm_status' => $status,
            'payment_bucket' => NcmOrder::BUCKET_CANCELLED,
        ];
        $delivered = $found['status'] === 'Delivered';
        $state = strtolower($found['state']);

        if ($state === 'cancelled') {
            return $closed('Cancelled');
        }

        if ($state === 'returned') {
            // Carried on by the row with the return's number, if there is one.
            $carried = ! self::isReturn($order->ncm_order_id)
                && NcmOrder::where('company_id', $order->company_id)
                    ->where('ncm_order_id', $order->ncm_order_id.'-RTV')
                    ->exists();

            if ($carried) {
                return $closed(self::MOVED_TO_RETURN);
            }

            return $delivered ? $closed('Returned') : $this->moved($order, $found['status'], $map);
        }

        if ($state === 'active') {
            // No longer a return, so the plain number carries the parcel, and
            // is opened again if the return had closed it.
            if (self::isReturn($order->ncm_order_id)) {
                $plain = NcmOrder::where('company_id', $order->company_id)
                    ->where('ncm_order_id', preg_replace('/-RTV$/i', '', $order->ncm_order_id))
                    ->first();

                if ($plain === null) {
                    return $this->moved($order, $found['status'], $map);
                }

                if ($plain->payment_bucket === NcmOrder::BUCKET_CANCELLED) {
                    $plain->forceFill($this->settle($plain, $found, $map))->save();
                }

                return $closed(self::RETURN_STOPPED);
            }

            if ($delivered) {
                $paid = NcmCodTransfer::where('company_id', $order->company_id)
                    ->whereIn('id', NcmCodTransferLine::where('company_id', $order->company_id)
                        ->where('ncm_order_id', $order->ncm_order_id)
                        ->select('ncm_cod_transfer_id'))
                    ->min('transfer_date');

                // Paid out before this order was known to be delivered.
                if ($paid !== null) {
                    return [
                        'ncm_status' => 'Delivered',
                        'payment_bucket' => NcmOrder::BUCKET_RELEASED,
                        'released_at' => $order->released_at ?? $paid,
                    ];
                }
            }

            return $this->moved($order, $found['status'], $map);
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function moved(NcmOrder $order, ?string $status, array $map): array
    {
        return $status === null ? [] : [
            'ncm_status' => $status,
            'payment_bucket' => $this->bucketFor($order->ncm_order_id, $status, $map),
        ];
    }

    /**
     * Match released NCM orders against the company's COD cashouts.
     *
     * NCM releases COD as a batch, not per order, so matching is done per
     * settlement date: the day's released total is compared with the COD
     * cashouts recorded for the same day. Where exactly one cashout covers the
     * day, the orders are linked to it so the page can drill through.
     *
     * @return int number of orders now in a matched state
     */
    public function reconcile(string $companyId): int
    {
        $matched = 0;

        foreach ($this->settlementDates($companyId) as $date => $orders) {
            $ncmTotal = round(array_sum(array_map(
                fn (NcmOrder $o) => (float) $o->payable_amount,
                $orders
            )), 2);

            $cashouts = CodCashout::where('company_id', $companyId)
                ->whereDateOn('date', $date)
                ->where('status', '!=', 'cancelled')
                ->get();

            $cashoutTotal = round((float) $cashouts->sum(
                fn (CodCashout $c) => (float) $c->total_cod_payment ?: (float) $c->collection_amount
            ), 2);

            $isMatch = $cashouts->isNotEmpty()
                && abs($ncmTotal - $cashoutTotal) <= self::TOLERANCE;

            $status = $cashouts->isEmpty()
                ? 'no_cashout'
                : ($isMatch ? 'matched' : 'mismatched');

            $linkId = $isMatch && $cashouts->count() === 1 ? $cashouts->first()->id : null;

            foreach ($orders as $order) {
                $order->update([
                    'match_status' => $status,
                    'cod_cashout_id' => $linkId ?? $order->cod_cashout_id,
                ]);
                if ($isMatch) {
                    $matched++;
                }
            }
        }

        return $matched;
    }

    /**
     * Released orders grouped by the date NCM settled them. Falls back to the
     * delivery date, then the order date, so an order that NCM marks paid
     * without a payment date still lands on a sensible day instead of being
     * dropped from reconciliation entirely.
     *
     * @return array<string, NcmOrder[]>
     */
    private function settlementDates(string $companyId): array
    {
        $grouped = [];

        NcmOrder::where('company_id', $companyId)
            ->where('payment_bucket', NcmOrder::BUCKET_RELEASED)
            ->orderBy('ncm_order_id')
            ->chunk(500, function ($orders) use (&$grouped) {
                foreach ($orders as $order) {
                    $date = $order->released_at ?? $order->delivered_at ?? $order->order_date;
                    if (! $date) {
                        continue;
                    }
                    $grouped[$date->toDateString()][] = $order;
                }
            });

        return $grouped;
    }

    /**
     * Totals the NCM page reads: what is still in transit, what NCM is holding
     * after delivery, what it has released, and how the released side lines up
     * with the COD cashouts on the books.
     */
    public function summary(string $companyId, ?string $from = null, ?string $to = null): array
    {
        $scoped = fn () => NcmOrder::where('company_id', $companyId)
            ->when($from, fn ($q) => $q->whereDateFrom('order_date', $from))
            ->when($to, fn ($q) => $q->whereDateUpTo('order_date', $to));

        $byBucket = $scoped()
            ->selectRaw('payment_bucket, COUNT(*) as orders, SUM(cod_amount) as cod, SUM(payable_amount) as payable')
            ->groupBy('payment_bucket')
            ->get()
            ->keyBy('payment_bucket');

        $bucket = fn (string $key) => [
            'orders' => (int) ($byBucket[$key]->orders ?? 0),
            'cod_amount' => round((float) ($byBucket[$key]->cod ?? 0), 2),
            'payable_amount' => round((float) ($byBucket[$key]->payable ?? 0), 2),
        ];

        // The cancelled bucket holds every order whose COD will never come. An
        // order called off and a parcel sent back are different news, though.
        $closed = $scoped()
            ->where('payment_bucket', NcmOrder::BUCKET_CANCELLED)
            ->whereNotIn('ncm_status', [self::MOVED_TO_RETURN, self::RETURN_STOPPED])
            ->selectRaw("CASE WHEN LOWER(ncm_status) LIKE '%cancel%' THEN 'called_off' ELSE 'returned' END as kind, COUNT(*) as orders, SUM(cod_amount) as cod")
            ->groupBy('kind')
            ->get()
            ->keyBy('kind');

        $kind = fn (string $key) => [
            'orders' => (int) ($closed[$key]->orders ?? 0),
            'cod_amount' => round((float) ($closed[$key]->cod ?? 0), 2),
        ];

        $byMatch = $scoped()
            ->where('payment_bucket', NcmOrder::BUCKET_RELEASED)
            ->selectRaw('match_status, COUNT(*) as orders, SUM(payable_amount) as payable')
            ->groupBy('match_status')
            ->get()
            ->keyBy('match_status');

        return [
            'in_transit' => $bucket(NcmOrder::BUCKET_IN_TRANSIT),
            'cod_pending' => $bucket(NcmOrder::BUCKET_COD_PENDING),
            'released' => $bucket(NcmOrder::BUCKET_RELEASED),
            'cancelled' => $bucket(NcmOrder::BUCKET_CANCELLED),
            'called_off' => $kind('called_off'),
            'returned' => $kind('returned'),
            'unknown' => $bucket(NcmOrder::BUCKET_UNKNOWN),
            'reconciliation' => [
                'matched' => [
                    'orders' => (int) ($byMatch['matched']->orders ?? 0),
                    'payable_amount' => round((float) ($byMatch['matched']->payable ?? 0), 2),
                ],
                'mismatched' => [
                    'orders' => (int) ($byMatch['mismatched']->orders ?? 0),
                    'payable_amount' => round((float) ($byMatch['mismatched']->payable ?? 0), 2),
                ],
                'no_cashout' => [
                    'orders' => (int) ($byMatch['no_cashout']->orders ?? 0),
                    'payable_amount' => round((float) ($byMatch['no_cashout']->payable ?? 0), 2),
                ],
            ],
            // Scraped order rows carry delivery statuses only, never a
            // settlement state, so without a release feed nothing can ever
            // leave cod_pending. Reported rather than left implicit: otherwise
            // "COD pending release" reads as a reconciled figure when it is
            // really "everything ever delivered", overstating the true amount by
            // whatever NCM has already paid out.
            'release_feed' => $this->releaseFeedStatus($companyId),
            'cod_release' => ($cfg = NcmConfig::where('company_id', $companyId)->first())
                ? $this->codReleaseStatus($cfg)
                : null,
        ];
    }

    /**
     * The whole COD refresh, with the outcome recorded where it can be read.
     *
     * Both callers — the Run Sync button and the hourly command — used to wrap
     * these two calls in a try/catch that logged to file and carried on. That
     * is why "no settlements" and "your IP is blocked by NCM's bot protection"
     * looked exactly the same from the screen, and why an hourly job could fail
     * every hour for weeks without anybody being told.
     *
     * The failure is still not allowed to fail the run: the orders are worth
     * having even when the COD feed is refused. It is just no longer silent.
     *
     * @return array{ok:bool, error:?string, pending?:array, transfers_seen?:int, transfers_new?:int, details?:array}
     */
    public function refreshCodPosition(NcmConfig $config): array
    {
        $config->forceFill(['cod_last_attempted_at' => now()])->save();

        try {
            $position = $this->syncCodPosition($config);
            $position['details'] = $this->syncTransferDetails($config);

            $config->forceFill(['cod_last_error' => null])->save();

            return ['ok' => true, 'error' => null] + $position;
        } catch (\Throwable $e) {
            $message = $e->getMessage();

            $config->forceFill(['cod_last_error' => $message])->save();

            Log::warning('NCM COD position refresh failed', [
                'company_id' => $config->company_id,
                'error' => $message,
            ]);

            return ['ok' => false, 'error' => $message];
        }
    }

    /**
     * NCM's pending figure, and the balance link's figures with it.
     *
     * The link has no reads of its own. It is brought up to date here, on the
     * sign-in this sync makes anyway, at the cost of one more page and only
     * for a company that has a link switched on.
     *
     * @return array{orders:int, cod:float, returned:float, charge:float, net:float}
     */
    private function readPending(NcmConfig $config): array
    {
        $link = NcmBalanceLink::where('company_id', $config->company_id)->where('enabled', true)->first();

        if (! $link) {
            return $this->client->fetchPendingCod($config);
        }

        $balance = $this->client->fetchBalance($config);
        $link->record($balance);

        return $balance['pending'];
    }

    /**
     * Pull NCM's own pending figure and its settlement batches.
     *
     * This is the feed the reconciliation was missing. Until it runs, "pending"
     * is derived from delivered orders and includes everything already paid —
     * on the live account that was 13.7x the real number.
     *
     * @return array{pending:array, transfers_seen:int, transfers_new:int}
     */
    public function syncCodPosition(NcmConfig $config, ?string $from = null, ?string $to = null): array
    {
        if (! $this->client instanceof PortalNcmClient) {
            throw new \RuntimeException(
                'COD position comes from the vendor portal; the API client cannot read it. Set NCM_CLIENT=portal.'
            );
        }

        $pending = $this->readPending($config);

        $config->forceFill([
            'pending_cod_amount' => $pending['net'],
            'pending_cod_orders' => $pending['orders'],
            'pending_cod_fetched_at' => now(),
        ])->save();

        return ['pending' => $pending] + $this->syncTransfers($config, $from, $to);
    }

    /**
     * The transfer list alone, for a range or for what is new.
     *
     * With no range it reads from a little before the newest transfer held, so
     * an hourly run costs a page and not NCM's whole history. The first run
     * holds nothing and reads all of it. The month behind today is always in
     * the window, which is where NCM could still correct one.
     *
     * @return array{transfers_seen:int, transfers_new:int}
     */
    public function syncTransfers(NcmConfig $config, ?string $from = null, ?string $to = null): array
    {
        if (! $this->client instanceof PortalNcmClient) {
            throw new \RuntimeException('COD transfers come from the vendor portal. Set NCM_CLIENT=portal.');
        }

        if ($from === null && $to === null) {
            $newest = NcmCodTransfer::where('company_id', $config->company_id)->max('transfer_date');

            if ($newest !== null) {
                $from = min(
                    Carbon::parse($newest)->subDays(3)->toDateString(),
                    now()->subDays(30)->toDateString(),
                );
                // Both ends, always: the portal's order list ignores a filter
                // that is only half filled in.
                $to = now()->addDay()->toDateString();
            }
        }

        $transfers = $this->client->fetchCodTransfers($config, $from, $to);
        $new = 0;

        foreach ($transfers as $t) {
            $existing = NcmCodTransfer::where('company_id', $config->company_id)
                ->where('cod_id', $t['cod_id'])
                ->first();

            if ($existing) {
                // Re-running a range refreshes in place, keeping any match.
                $existing->update([
                    'transfer_date' => $t['transfer_date'],
                    'orders_count' => $t['orders_count'],
                    'amount' => $t['amount'],
                ]);

                continue;
            }

            NcmCodTransfer::create([
                'company_id' => $config->company_id,
                'cod_id' => $t['cod_id'],
                'transfer_date' => $t['transfer_date'],
                'orders_count' => $t['orders_count'],
                'amount' => $t['amount'],
                'match_status' => 'unmatched',
            ]);
            $new++;
        }

        return ['transfers_seen' => count($transfers), 'transfers_new' => $new];
    }

    /**
     * Walk undetailed COD settlements and mark the orders they paid for.
     *
     * A transfer row is only a batch total; its CSV export lists the orders.
     * Marking those released is what finally moves money out of "pending" at
     * order level, so the reconciliation has both halves.
     *
     * Bounded per run — one request per settlement and there are hundreds —
     * oldest-undetailed first, so repeated runs walk the backlog.
     *
     * @return array{transfers:int, orders_released:int, failed:int}
     */
    public function syncTransferDetails(NcmConfig $config, int $limit = 25): array
    {
        return $this->readStatements(
            $config,
            NcmCodTransfer::where('company_id', $config->company_id)
                ->whereNull('details_synced_at')
                ->orderByDesc('transfer_date')
                ->limit($limit)
                ->get(),
        );
    }

    /**
     * Pull a range on somebody's say-so: the transfers in it, and the statement
     * of every one whose figures are not held yet.
     *
     * Unlike the hourly walk this also re-reads transfers detailed before
     * statements were stored, because their COD and charges were never kept.
     *
     * @return array{transfers_seen:int, transfers_new:int, details:array}
     */
    public function pullTransfers(NcmConfig $config, string $from, string $to): array
    {
        $seen = $this->syncTransfers($config, $from, $to);

        $details = $this->readStatements(
            $config,
            NcmCodTransfer::where('company_id', $config->company_id)
                ->whereDateFrom('transfer_date', $from)
                ->whereDateUpTo('transfer_date', $to)
                ->whereNull('statement_net')
                ->orderBy('transfer_date')
                ->get(),
        );

        return $seen + ['details' => $details];
    }

    /**
     * @param  iterable<NcmCodTransfer>  $transfers
     * @return array{transfers:int, orders_released:int, failed:int}
     */
    private function readStatements(NcmConfig $config, iterable $transfers): array
    {
        if (! $this->client instanceof PortalNcmClient) {
            throw new \RuntimeException('Transfer details come from the vendor portal.');
        }

        $counts = ['transfers' => 0, 'orders_released' => 0, 'failed' => 0];

        foreach ($transfers as $transfer) {
            if ($counts['transfers'] > 0) {
                usleep(max(0, (int) config('services.ncm.pause_ms')) * 1000);
            }
            $counts['transfers']++;

            try {
                $rows = $this->client->fetchTransferOrders($config, $transfer->cod_id);
            } catch (\Throwable $e) {
                $counts['failed']++;
                Log::warning('NCM transfer detail failed', [
                    'company_id' => $config->company_id,
                    'cod_id' => $transfer->cod_id,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            $counts['orders_released'] += $this->storeStatement($config, $transfer, $rows);
        }

        return $counts;
    }

    /**
     * Keep one statement: its lines, its totals, and the orders it settled.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return int how many orders we hold were marked released
     */
    private function storeStatement(NcmConfig $config, NcmCodTransfer $transfer, array $rows): int
    {
        $totals = ['cod' => 0, 'charge' => 0, 'credit' => 0, 'net' => 0];
        $lines = [];

        // Whole paisa throughout, so two hundred additions cannot drift.
        $paisa = fn ($v) => (int) round(((float) $v) * 100);

        foreach ($rows as $row) {
            $cod = $paisa($row['cod'] ?? 0);
            $charge = $paisa($row['charge'] ?? 0);
            $net = $paisa($row['net'] ?? 0);

            $totals['cod'] += $cod;
            $totals[$charge < 0 ? 'credit' : 'charge'] += abs($charge);
            $totals['net'] += $net;

            // An order listed twice in one statement is one line holding both.
            $id = (string) $row['order_id'];
            $lines[$id] ??= $row + ['paisa' => [0, 0, 0]];
            $lines[$id]['paisa'][0] += $cod;
            $lines[$id]['paisa'][1] += $charge;
            $lines[$id]['paisa'][2] += $net;
        }

        $matched = 0;

        foreach ($lines as $id => $row) {
            $id = (string) $id;

            // The statement line, kept whether or not we hold the order.
            // A settlement may pay for an order older than any history we
            // ever pulled, and dropping the line because the order is
            // missing would understate the invoice by exactly the amount
            // we are least likely to notice.
            NcmCodTransferLine::updateOrCreate(
                [
                    'ncm_cod_transfer_id' => $transfer->id,
                    'ncm_order_id' => $id,
                ],
                [
                    'company_id' => $config->company_id,
                    'reference' => $row['reference'] ?? null,
                    'customer_name' => $row['customer_name'] ?? null,
                    'cod' => $row['paisa'][0] / 100,
                    'charge' => $row['paisa'][1] / 100,
                    'net' => $row['paisa'][2] / 100,
                ],
            );

            $order = NcmOrder::where('company_id', $config->company_id)
                ->where('ncm_order_id', $id)
                ->first();

            if (! $order) {
                // Settled an order we never pulled. Not an error — the
                // order history may not reach that far back.
                continue;
            }

            $order->update([
                'payment_bucket' => NcmOrder::BUCKET_RELEASED,
                // The settlement date is the day the money moved, and it is
                // what the COD-cashout reconciliation matches on.
                'released_at' => $order->released_at ?? $transfer->transfer_date,
            ]);
            $matched++;
        }

        $transfer->update([
            'details_synced_at' => now(),
            'orders_matched' => $matched,
            'statement_orders' => count($rows),
            'statement_cod' => $totals['cod'] / 100,
            'statement_charge' => $totals['charge'] / 100,
            'statement_credit' => $totals['credit'] / 100,
            'statement_net' => $totals['net'] / 100,
        ]);

        return $matched;
    }

    /**
     * Is enough COD sitting unreleased to be worth asking NCM about?
     *
     * The guard matters more than the arithmetic. Until something populates the
     * released bucket, "pending" is every order ever delivered — it includes
     * COD that NCM has already paid out, so it only ever grows and will cross
     * any threshold eventually. Raising a release ticket off that number would
     * be asking for money already received. So while the release feed is
     * inactive this reports `blocked` and never `reached`, whatever the total
     * says.
     *
     * @return array{
     *   threshold:float, pending:float, reached:bool, blocked:bool,
     *   auto_ticket:bool, reason:string|null
     * }
     */
    public function codReleaseStatus(NcmConfig $config): array
    {
        $threshold = (float) ($config->cod_release_threshold ?: 0);

        // NCM's own figure when we have it: it nets returns and charges and
        // excludes what has already been transferred. The locally-derived
        // fallback is every order ever delivered, which is why it is only
        // trusted when NCM's is absent — and flagged as blocked when it is.
        $fromNcm = $config->pending_cod_fetched_at !== null;

        $pending = $fromNcm
            ? (float) $config->pending_cod_amount
            : (float) NcmOrder::where('company_id', $config->company_id)
                ->where('payment_bucket', NcmOrder::BUCKET_COD_PENDING)
                ->sum('payable_amount');

        $blocked = ! $fromNcm;

        return [
            'threshold' => round($threshold, 2),
            'pending' => round($pending, 2),
            // Deliberately false while blocked: a caller that only checks
            // `reached` must not be able to act on an unreliable figure.
            'reached' => ! $blocked && $threshold > 0 && $pending >= $threshold,
            'blocked' => $blocked,
            'source' => $fromNcm ? 'ncm' : 'derived',
            'fetched_at' => $config->pending_cod_fetched_at,
            'auto_ticket' => (bool) $config->cod_release_auto_ticket,
            'reason' => $blocked
                ? 'Pending COD still includes everything NCM has already paid out, because no '
                    .'release has ever been recorded. A release ticket raised on this figure would '
                    .'be asking for money already received, so the threshold is not evaluated.'
                : null,
        ];
    }

    /**
     * @return array{active:bool, released_orders:int, warning:string|null}
     */
    private function releaseFeedStatus(string $companyId): array
    {
        $config = NcmConfig::where('company_id', $companyId)->first();
        $released = NcmOrder::where('company_id', $companyId)
            ->where('payment_bucket', NcmOrder::BUCKET_RELEASED)
            ->count();

        // A recorded COD transfer is a release, whatever the order statuses say.
        $released += NcmCodTransfer::where('company_id', $companyId)->count();

        // The honest test is the data, not the configuration: a feed that is
        // set up but has never produced a release is indistinguishable, from
        // the number's point of view, from no feed at all.
        $active = $released > 0;

        return [
            'active' => $active,
            'released_orders' => $released,
            'warning' => $active ? null : (
                'No COD release has ever been recorded, so "pending release" includes everything '
                .'NCM has already paid out and overstates the true figure. Order history carries '
                .'delivery statuses only; releases arrive via the settlement report or webhook.'
            ),
        ];
    }

    /**
     * Per-date comparison of NCM's released COD against the COD cashouts
     * recorded for the same day — the row-level view behind the summary.
     */
    public function reconciliationRows(string $companyId, ?string $from = null, ?string $to = null): array
    {
        $rows = [];

        foreach ($this->settlementDates($companyId) as $date => $orders) {
            if ($from && $date < $from) {
                continue;
            }
            if ($to && $date > $to) {
                continue;
            }

            $ncmTotal = round(array_sum(array_map(
                fn (NcmOrder $o) => (float) $o->payable_amount,
                $orders
            )), 2);

            $cashouts = CodCashout::where('company_id', $companyId)
                ->whereDateOn('date', $date)
                ->where('status', '!=', 'cancelled')
                ->get();

            $cashoutTotal = round((float) $cashouts->sum(
                fn (CodCashout $c) => (float) $c->total_cod_payment ?: (float) $c->collection_amount
            ), 2);

            $rows[] = [
                'date' => $date,
                'ncm_orders' => count($orders),
                'ncm_released' => $ncmTotal,
                'cashout_count' => $cashouts->count(),
                'cashout_total' => $cashoutTotal,
                'gap' => round($ncmTotal - $cashoutTotal, 2),
                'status' => $cashouts->isEmpty()
                    ? 'no_cashout'
                    : (abs($ncmTotal - $cashoutTotal) <= self::TOLERANCE ? 'matched' : 'mismatched'),
            ];
        }

        usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return $rows;
    }
}
