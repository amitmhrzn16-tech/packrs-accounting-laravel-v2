<?php

namespace App\Console\Commands;

use App\Models\ParcelTrackingLink;
use App\Services\Dms\Tracking\TrackingReader;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Reads the parcels the website may be asked about. Does nothing for a company without a link. */
class TrackParcels extends Command
{
    protected $signature = 'dms:track-parcels {--new : Only links that have never been read}';

    protected $description = 'Read the parcels changed in the DMS, for tracking by mobile number on the website';

    public function handle(TrackingReader $reader): int
    {
        if (! config('services.dms.live_sync')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false).');

            return self::SUCCESS;
        }

        $failed = false;
        $links = ParcelTrackingLink::with('company')->where('enabled', true)
            // One that failed waits for the next hour, or the DMS would be asked every minute.
            ->when($this->option('new'), fn ($q) => $q->whereNull('read_at')->whereNull('problem'))->get();
        foreach ($links as $link) {
            try {
                $read = $reader->work($link, CarbonImmutable::instance($link->company->now()));
                $this->info("{$link->company_id}: {$read} parcel(s).");
            } catch (\Throwable $e) {
                // What was read before stays, and the page says why it is old.
                report($e);
                $link->forceFill(['problem' => mb_substr($e->getMessage(), 0, 500)])->save();
                $this->error("{$link->company_id}: {$e->getMessage()}");
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
