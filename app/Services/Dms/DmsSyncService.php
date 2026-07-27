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
 *   fetch client deliveries  →  store as dms_synced_transactions
 *   →  reconcile per rider against their in-app daily-collection submission
 *   →  finalise the sync log.
 *
 * NOTE: deduction of each client's outstanding COD and client statements /
 * billing are intentionally NOT done here — they move real balances and their
 * rules aren't defined yet. This service is the read-only reconciliation
 * foundation those steps will build on.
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
            $records = $this->client->fetchDeliveries($config, $date);

            DB::transaction(function () use ($config, $date, $records, $log) {
                // Re-running a date is idempotent: drop the prior rows for it.
                DmsSyncedTransaction::where('company_id', $config->company_id)
                    ->whereDate('dms_date', $date)
                    ->delete();

                $riderStatuses = $this->reconcileByRider($config->company_id, $date, $records);

                $matched = 0;
                foreach ($records as $r) {
                    $status = $riderStatuses[$this->riderKey($r->riderName)] ?? 'unmatched';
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
                        'dms_particulars' => "{$r->packages} pkg · rider " . ($r->riderName ?? '—'),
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
                ->whereDate('date', $date)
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
