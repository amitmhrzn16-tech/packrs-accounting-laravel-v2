<?php

namespace App\Console\Commands;

use App\Services\Dms\Sorting\PlaceCounter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Count a year of DMS parcels by place. Does nothing by day, or for a company that has it off. */
class CountDeliveryPlaces extends Command
{
    protected $signature = 'dms:count-places';

    protected $description = 'Count a year of inside-valley parcels by place, for the Delivery Areas page';

    public function handle(PlaceCounter $counter): int
    {
        foreach ($counter->work(CarbonImmutable::now()) as $line) {
            $this->info($line);
        }

        return self::SUCCESS;
    }
}
