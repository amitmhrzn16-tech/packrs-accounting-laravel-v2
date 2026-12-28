<?php

namespace App\Console\Commands;

use App\Models\VendorFigures;
use App\Services\Vendors\FiguresForMarketing;
use Illuminate\Console\Command;

/** Read the DMS's COD report for the marketing site, for a company that is asked for it and has none fresh. */
class ReadVendorFigures extends Command
{
    protected $signature = 'vendors:figures';

    protected $description = "Read each vendor's parcels and COD from the DMS for the marketing site";

    public function handle(FiguresForMarketing $figures): int
    {
        foreach (VendorFigures::with('company')->get() as $kept) {
            if ($figures->isDue($kept)) {
                $figures->read($kept);
            }
        }

        return self::SUCCESS;
    }
}
