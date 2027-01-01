<?php

namespace App\Console\Commands;

use App\Models\VendorActivity;
use App\Services\Vendors\ActivityForMarketing;
use Illuminate\Console\Command;

/** Who stopped sending and who sends less, for a company whose marketing site asks for it. */
class ReadVendorActivity extends Command
{
    protected $signature = 'vendors:activity';

    protected $description = "Read each vendor's last parcel and recent parcels from the DMS for the marketing site";

    public function handle(ActivityForMarketing $activity): int
    {
        foreach (VendorActivity::with('company')->get() as $kept) {
            $activity->read($kept);
        }

        return self::SUCCESS;
    }
}
