<?php

namespace App\Console\Commands;

use App\Models\PickupSetting;
use App\Services\Pickups\PickupDay;
use Illuminate\Console\Command;

/** Ask vendors about today's pickups and give each yes a rider. Does nothing for a company that has it off. */
class RunPickups extends Command
{
    protected $signature = 'pickups:run';

    protected $description = 'Ask vendors about today\'s pickups, and give each yes a rider';

    public function handle(PickupDay $day): int
    {
        $failed = false;
        foreach (PickupSetting::with('company')->where('enabled', true)->get() as $setting) {
            try {
                $day->run($setting);
            } catch (\Throwable $e) {
                // One company must not stop the next.
                report($e);
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
