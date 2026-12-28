<?php

namespace App\Console\Commands;

use App\Models\DmsSyncConfig;
use App\Models\Staff;
use App\Services\Riders\RiderAlerts;
use Illuminate\Console\Command;

/** Each morning, one alert to every rider with days to hand in. Companies without the DMS are left out. */
class RemindRiders extends Command
{
    protected $signature = 'riders:remind-missed';

    protected $description = 'Alert riders who still have days to hand in';

    public function handle(RiderAlerts $alerts): int
    {
        $failed = false;
        $told = 0;
        $riders = Staff::with('company')->where('is_active', true)->where('can_login', true)
            ->whereIn('company_id', DmsSyncConfig::where('sync_enabled', true)->select('company_id'));
        foreach ($riders->lazyById(100) as $staff) {
            try {
                $told += $alerts->missed($staff) === null ? 0 : 1;
            } catch (\Throwable $e) {
                // One rider must not stop the next.
                report($e);
                $failed = true;
            }
        }
        $alerts->forget();
        $this->info("Told {$told}.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
