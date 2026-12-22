<?php

namespace App\Services\Dms;

use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncedTransaction;
use App\Models\DmsSyncLog;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Orchestrates a DMS sync for one company + date:
 *   fetch the day's packages  →  store them, roll COD into each vendor's ledger
 *   →  derive the aggregate rows as dms_synced_transactions
 *   →  reconcile per rider against their in-app daily-collection submission
 *   →  finalise the sync log.
 *
 * A driver that can answer at package granularity ({@see DmsVendorClient}) is
 * fetched once and both halves are derived from that single response, so the
 * aggregates can never drift from the packages they came from. A driver that
 * only implements {@see DmsClient} still produces the rider reconciliation —
 * the package tables simply stay empty for that company.
 *
 * Vendor COD ledgers and posting live in {@see DmsPackageSyncService}; see its
 * docblock for what does and does not reach the books.
 */
class DmsSyncService
{
    /** COD amounts within this tolerance count as a match. */
    private const TOLERANCE = 0.01;

    /**
     * After this long, a log still saying `running` is not running.
     *
     * Nothing in this class could ever clear that status. It is set before the
     * fetch and overwritten after it, and both the success path and the `catch`
     * below are inside the same PHP request — so a request that dies without
     * running either, which is exactly what a web server does when it hits its
     * own time limit, leaves the row saying `running` for ever. The page then
     * shows a run with no result, no counts and no reason, which is what
     * "unable to sync" looked like from the outside.
     *
     * Generously beyond any request a web server will allow, so this can never
     * mistake a sync that is genuinely still working for an abandoned one.
     */
    private const ABANDONED_AFTER_MINUTES = 30;

    public function __construct(private readonly DmsClient $client) {}

    public function sync(DmsSyncConfig $config, string $date, string $syncType = 'manual'): DmsSyncLog
    {
        $this->closeAbandonedRuns($config);

        $log = DmsSyncLog::create([
            'config_id' => $config->id,
            'sync_type' => $syncType,
            'status' => 'running',
            'sync_date' => $date,
            'started_at' => now(),
        ]);

        try {
            $packageResult = null;

            if ($this->client instanceof DmsVendorClient) {
                // One fetch feeds both halves. The package phase writes its own
                // rows; the aggregates below are derived from the same records.
                // Not wrapped in a transaction here: it reads the DMS for
                // minutes first, and opens its own once it has the rows.
                $packageResult = (new DmsPackageSyncService($this->client))->sync($config, $date, $log->id);

                $records = $this->withAssignedRiders($config->company_id, array_values(array_filter(array_map(
                    DmsDeliveryRecord::fromPackage(...),
                    $packageResult['packages'],
                ))));
            } else {
                $records = $this->client->fetchDeliveries($config, $date);
            }

            DB::transaction(function () use ($config, $date, $records, $log, $packageResult) {
                // Re-running a date is idempotent: drop the prior rows for it.
                DmsSyncedTransaction::where('company_id', $config->company_id)
                    ->whereDateOn('dms_date', $date)
                    ->delete();

                // Riders belong to the courier. On a vendor-side company there
                // are none, so reconciling would mark every row `unmatched` and
                // report a discrepancy that doesn't exist.
                $riderStatuses = $config->reconcilesRiders()
                    ? $this->reconcileByRider($config->company_id, $date, $records)
                    : [];

                // `not_applicable` rather than `unmatched`: a vendor-side row
                // isn't an unresolved discrepancy, it's a check that doesn't
                // apply. Reporting it as unmatched would cry wolf on every row.
                $default = $config->reconcilesRiders() ? 'unmatched' : 'not_applicable';

                $matched = 0;
                foreach ($records as $r) {
                    $status = $riderStatuses[$this->riderKey($r->riderName)] ?? $default;
                    if ($status === 'matched') {
                        $matched++;
                    }

                    DmsSyncedTransaction::create([
                        'sync_log_id' => $log->id,
                        'company_id' => $config->company_id,
                        'dms_type' => 'delivery',
                        'dms_date' => $r->date,
                        'dms_account' => $r->clientName,
                        'dms_category' => 'cod',
                        'dms_particulars' => "{$r->packages} pkg · rider ".($r->riderName ?? '—'),
                        'dms_amount' => $r->codAmount,
                        'dms_branch' => $r->branch ?? $config->branch_name ?? '',
                        'match_status' => $status,
                        'transaction_id' => null,
                        'created_at' => now(),
                    ]);
                }

                $log->update([
                    'status' => 'completed',
                    'matched_count' => $matched,
                    'new_count' => count($records) - $matched,
                    'package_count' => $packageResult['stored'] ?? 0,
                    'vendor_count' => $packageResult['vendors'] ?? 0,
                    'posted_count' => $packageResult['posted'] ?? 0,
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
     * Name the rider on rows whose report did not.
     *
     * The package fetch reads All Packages, which has no rider column, so its
     * rows arrive riderless and every one reconciled as `unmatched`. The rider
     * sync (`dms:sync-riders`) stores who had each parcel; this reads that.
     *
     * @param  DmsDeliveryRecord[]  $records
     * @return DmsDeliveryRecord[]
     */
    private function withAssignedRiders(string $companyId, array $records): array
    {
        $missing = array_values(array_filter(array_map(
            fn (DmsDeliveryRecord $r) => $r->riderName === null ? $r->clientRef : null,
            $records,
        )));

        if ($missing === []) {
            return $records;
        }

        $riders = [];
        foreach (array_chunk($missing, 500) as $chunk) {
            $riders += DmsRiderAssignment::where('company_id', $companyId)
                ->whereIn('package_number', $chunk)
                ->pluck('rider_name', 'package_number')
                ->all();
        }

        return array_map(
            fn (DmsDeliveryRecord $r) => $r->riderName === null && isset($riders[$r->clientRef])
                ? new DmsDeliveryRecord(
                    clientName: $r->clientName,
                    clientRef: $r->clientRef,
                    riderName: $riders[$r->clientRef],
                    riderRef: $r->riderRef,
                    packages: $r->packages,
                    codAmount: $r->codAmount,
                    date: $r->date,
                    branch: $r->branch,
                    status: $r->status,
                )
                : $r,
            $records,
        );
    }

    /**
     * Write the ending onto runs that never got one.
     *
     * A run killed by the web server mid-fetch cannot record its own failure —
     * the kill happens outside PHP, so neither the update below nor the `catch`
     * around it ever executes. The next sync is the first moment anything is in
     * a position to say what became of it, so it says so, rather than leaving a
     * row that claims to still be working weeks later.
     *
     * The cutoff means this can only ever touch a run that is genuinely over;
     * a sync still in flight, including one started by the scheduler a minute
     * ago, is left alone.
     */
    private function closeAbandonedRuns(DmsSyncConfig $config): void
    {
        DmsSyncLog::where('config_id', $config->id)
            ->where('status', 'running')
            ->whereNull('completed_at')
            ->where('started_at', '<', now()->subMinutes(self::ABANDONED_AFTER_MINUTES))
            ->update([
                'status' => 'failed',
                'error_message' => 'This run never finished. It was still working when the process '
                    .'ended, which means it was cut off from outside PHP — a web-server or '
                    .'PHP-FPM time limit, a worker restart, or a deploy — so it could not record '
                    .'its own failure. The DMS scrape now stops itself before that can happen; a '
                    .'run that still ends this way is taking longer than the host allows, so sync '
                    .'a narrower date range or raise the request time limit on the server.',
                'completed_at' => now(),
            ]);
    }

    /**
     * Per rider: compare the DMS-reported COD they collected against what they
     * actually submitted in-app that day. Returns riderKey => status
     * (matched | short | over | unmatched).
     *
     * @param  DmsDeliveryRecord[]  $records
     * @return array<string,string>
     */
    private function reconcileByRider(string $companyId, string $date, array $records): array
    {
        $expectedByRider = [];
        foreach ($records as $r) {
            $expectedByRider[$this->riderKey($r->riderName)] = ($expectedByRider[$this->riderKey($r->riderName)] ?? 0) + $r->codAmount;
        }

        $statuses = [];
        foreach ($expectedByRider as $key => $expected) {
            $staff = Staff::where('company_id', $companyId)
                ->whereRaw('LOWER(name) = ?', [$key])
                ->first();

            if (! $staff) {
                $statuses[$key] = 'unmatched';

                continue;
            }

            $collection = DailyCollection::where('company_id', $companyId)
                ->where('staff_id', $staff->id)
                ->whereDateOn('date', $date)
                ->first();

            if (! $collection) {
                $statuses[$key] = 'unmatched';

                continue;
            }

            $submitted = (float) $collection->cash_in + (float) $collection->fonepay_in;
            $diff = $submitted - $expected;

            $statuses[$key] = abs($diff) < self::TOLERANCE
                ? 'matched'
                : ($diff < 0 ? 'short' : 'over');
        }

        return $statuses;
    }

    private function riderKey(?string $riderName): string
    {
        return Str::lower(trim((string) $riderName));
    }
}
