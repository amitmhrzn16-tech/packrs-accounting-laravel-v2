<?php

namespace App\Console\Commands;

use App\Models\VendorRebateSetting;
use App\Services\Vendors\Rebates\ChargeReader;
use Illuminate\Console\Command;

/** This month's and last month's DMS invoices for the vendor rebates, twice a day, or a month somebody asked for. */
class ReadRebateMonths extends Command
{
    protected $signature = 'vendors:rebates';

    protected $description = "Read vendors' parcels and delivery charges by month from the DMS for their rebates";

    public function handle(ChargeReader $reader): int
    {
        foreach (VendorRebateSetting::with('company')->where('enabled', true)->get() as $setting) {
            foreach ($reader->due($setting) as $month) {
                $this->info("{$setting->company_id}: {$month} ".($reader->read($setting, $month) ? 'read' : 'failed'));
            }
        }

        return self::SUCCESS;
    }
}
