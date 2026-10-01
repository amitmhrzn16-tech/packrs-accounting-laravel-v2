<?php

namespace App\Services\Dms;

use App\Models\DailyCollection;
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

    public function __construct(private readonly DmsClient $client) {}

    public function sync(DmsSyncConfig $config, string $date, string $syncType = 'manual'): DmsSyncLog
    {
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
                $packageResult = DB::transaction(
                    fn () => (new DmsPackageSyncService($this->client))->sync($config, $date, $log->id)
                );

                $records = array_values(array_filter(array_map(
                    DmsDeliveryRecord::fromPackage(...),
                    $packageResult['packages'],
                )));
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
