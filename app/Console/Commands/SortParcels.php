<?php

namespace App\Console\Commands;

use App\Services\Dms\Sorting\SortingRunner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Sort new parcels to riders by area. Does nothing for a company that has it off. */
class SortParcels extends Command
{
    protected $signature = 'dms:sort-parcels';

    protected $description = 'Sort new DMS parcels to riders by area, and post the day\'s list';

    public function handle(SortingRunner $runner): int
    {
        foreach ($runner->work(CarbonImmutable::now()) as $line) {
            $this->info($line);
        }

        return self::SUCCESS;
    }
}
