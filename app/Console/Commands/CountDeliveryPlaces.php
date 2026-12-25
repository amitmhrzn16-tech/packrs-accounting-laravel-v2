<?php

namespace App\Console\Commands;

use App\Services\Dms\Forecast\ForecastReader;
use App\Services\Dms\Sorting\PlaceCounter;
use App\Services\Dms\Sorting\RiderLessons;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * The night's reading of past parcels: how many each day had, then by rider to
 * learn from, then a year by place. One after the other, because the panel is
 * slow. By day it reads today's count once an hour and nothing else. Does
 * nothing for a company that has them off.
 */
class CountDeliveryPlaces extends Command
{
    protected $signature = 'dms:count-places';

    protected $description = 'Read past parcels: by day for Busy Days, by rider for sorting, and by place for Delivery Areas';

    public function handle(ForecastReader $days, RiderLessons $lessons, PlaceCounter $counter): int
    {
        $now = CarbonImmutable::now();
        foreach ($days->work($now) ?: $lessons->work($now) ?: $counter->work($now) as $line) {
            $this->info($line);
        }

        return self::SUCCESS;
    }
}
