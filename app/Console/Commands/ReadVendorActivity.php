<?php

namespace App\Console\Commands;

use App\Models\VendorActivity;
use App\Services\Vendors\ActivityForMarketing;
use App\Services\Vendors\Parcels\MonthlyParcels;
use Illuminate\Console\Command;

/** Who stopped sending and who sends less, for a company whose marketing site asks for it. */
class ReadVendorActivity extends Command
{
    protected $signature = 'vendors:activity';

    protected $description = "Read each vendor's last parcel and recent parcels from the DMS for the marketing site";

    public function handle(ActivityForMarketing $activity, MonthlyParcels $months): int
    {
        foreach (VendorActivity::with('company')->get() as $kept) {
            // One or the other: a month is as much asking as the DMS should get in a run.
            if ($activity->read($kept) === 0) {
                $months->read($kept->refresh());
            }
        }

        return self::SUCCESS;
    }
}
