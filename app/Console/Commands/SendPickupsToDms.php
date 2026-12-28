<?php

namespace App\Console\Commands;

use App\Models\PickupSetting;
use App\Services\Pickups\PickupsToDms;
use Illuminate\Console\Command;

/** Writes the checked pickups of today into the DMS. Does nothing for a company that has it off. */
class SendPickupsToDms extends Command
{
    protected $signature = 'pickups:dms';

    protected $description = 'Write today\'s checked pickups into the DMS';

    public function handle(PickupsToDms $dms): int
    {
        $failed = false;
        foreach (PickupSetting::with('company')->where('dms_mode', '!=', PickupSetting::DMS_OFF)->get() as $setting) {
            try {
                $dms->run($setting);
            } catch (\Throwable $e) {
                // One company must not stop the next.
                report($e);
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
