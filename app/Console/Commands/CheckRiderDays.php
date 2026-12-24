<?php

namespace App\Console\Commands;

use App\Models\DmsSyncConfig;
use App\Models\RiderDmsCheck;
use App\Services\Dms\DmsRiderAssignmentSyncService;
use Illuminate\Console\Command;

/**
 * Reads one rider's day from the DMS again, for riders who asked while filling
 * in their collection. A couple of searches each, one rider at a time.
 */
class CheckRiderDays extends Command
{
    protected $signature = 'dms:check-riders';

    protected $description = 'Read the days riders asked for from the DMS again';

    /** Past this the next minute's run carries on. */
    private const BUDGET_SECONDS = 240;

    public function handle(DmsRiderAssignmentSyncService $sync): int
    {
        $until = microtime(true) + self::BUDGET_SECONDS;

        foreach (RiderDmsCheck::whereNull('finished_at')->orderBy('requested_at')->limit(20)->get() as $check) {
            if (microtime(true) > $until) {
                break;
            }
            try {
                $config = DmsSyncConfig::where('company_id', $check->company_id)->where('sync_enabled', true)->first()
                    ?? throw new \RuntimeException('No DMS connection is switched on for this company.');
                $sync->syncRider($config, (string) $check->staff_id, $check->date->toDateString());
                $error = null;
            } catch (\Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 500);
            }
            $check->update(['finished_at' => now(), 'error' => $error]);
            $this->line($error ?? 'Read one rider\'s day.');
        }

        return self::SUCCESS;
    }
}
