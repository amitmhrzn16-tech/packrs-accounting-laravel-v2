<?php

namespace App\Console\Commands;

use App\Services\Vendors\NewVendor\NewVendorRunner;
use Illuminate\Console\Command;

/** Make the vendors approved in marketing. Does nothing for a company that has it off. */
class MakeNewVendors extends Command
{
    protected $signature = 'vendors:make-new';

    protected $description = 'Make vendors approved in marketing, here and in the DMS';

    public function handle(NewVendorRunner $runner): int
    {
        foreach ($runner->work() as $line) {
            $this->info($line);
        }

        return self::SUCCESS;
    }
}
