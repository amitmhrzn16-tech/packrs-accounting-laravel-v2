<?php

namespace App\Console\Commands;

use App\Services\Dms\Sorting\PlaceCounter;
use App\Services\Dms\Sorting\RiderLessons;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * The night's reading of past parcels: by rider to learn from, then a year by
 * place. One after the other, because the panel is slow. Does nothing by day,
 * or for a company that has them off.
 */
class CountDeliveryPlaces extends Command
{
    protected $signature = 'dms:count-places';

    protected $description = 'Read past inside-valley parcels at night: by rider for sorting, and by place for the Delivery Areas page';

    public function handle(RiderLessons $lessons, PlaceCounter $counter): int
    {
        $now = CarbonImmutable::now();
        foreach ($lessons->work($now) ?: $counter->work($now) as $line) {
            $this->info($line);
        }

        return self::SUCCESS;
    }
}
