<?php

namespace App\Console\Commands;

use App\Services\Dms\LabelEntry\LabelEntryRunner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Decide the WhatsApp labels that came in. Does nothing for a company that has it off. */
class EnterLabels extends Command
{
    protected $signature = 'dms:enter-labels';

    protected $description = 'Enter parcels in the DMS from the labels read in WhatsApp';

    public function handle(LabelEntryRunner $runner): int
    {
        foreach ($runner->work(CarbonImmutable::now()) as $line) {
            $this->info($line);
        }

        return self::SUCCESS;
    }
}
