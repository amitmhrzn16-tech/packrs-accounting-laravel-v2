<?php

namespace App\Console\Commands;

use App\Models\VendorRebateSetting;
use App\Services\Vendors\Rebates\ChargeReader;
use App\Services\Vendors\Rebates\ParcelReader;
use Illuminate\Console\Command;

/** This month's and last month's DMS invoices for the vendor rebates, twice a day, or a month somebody asked for. Then the chosen vendors' parcels, a minute's worth at a time. */
class ReadRebateMonths extends Command
{
    protected $signature = 'vendors:rebates';

    protected $description = "Read vendors' parcels and delivery charges by month from the DMS for their rebates";

    public function handle(ChargeReader $reader, ParcelReader $parcels): int
    {
        foreach (VendorRebateSetting::with('company')->where('enabled', true)->get() as $setting) {
            foreach ($reader->due($setting) as $month) {
                $this->info("{$setting->company_id}: {$month} ".($reader->read($setting, $month) ? 'read' : 'failed'));
            }
            if (($read = $parcels->run($setting)) > 0) {
                $this->info("{$setting->company_id}: {$read} parcels read");
            }
        }

        return self::SUCCESS;
    }
}
