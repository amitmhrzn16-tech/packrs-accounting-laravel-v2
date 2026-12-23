<?php

namespace App\Console\Commands;

use App\Models\VendorMessageSettings;
use App\Services\VendorMessages\Inbox;
use App\Services\VendorMessages\LateParcels;
use App\Services\VendorMessages\Notices;
use App\Services\VendorMessages\VendorPhones;
use Illuminate\Console\Command;

/**
 * Answer waiting vendors, and send the evening report and the COD payments.
 *
 * Every minute, and nothing at all for a company whose switches are off.
 * With --phones it reads the vendors' numbers from the DMS instead, and with
 * --open which parcels are open, once a day.
 */
class RunVendorMessages extends Command
{
    protected $signature = 'vendors:messages
        {--phones : Read the vendors\' own numbers from the DMS}
        {--open : Read from the DMS which parcels are still open}';

    protected $description = 'Send the automatic WhatsApp and SMS messages to vendors';

    public function handle(Inbox $inbox, Notices $notices, VendorPhones $phones, LateParcels $late): int
    {
        $failed = false;
        foreach (VendorMessageSettings::with('company')->get() as $s) {
            $jobs = match (true) {
                (bool) $this->option('phones') => [fn () => ($s->replies_on || $s->day_on || $s->paid_on) && $phones->sync($s->company_id)],
                (bool) $this->option('open') => [fn () => ($s->replies_on || $s->day_on)
                    && $s->open_read_on?->toDateString() !== $s->company->now()->toDateString() && $late->read($s)],
                default => [fn () => $inbox->run($s), fn () => $notices->run($s)],
            };
            foreach ($jobs as $job) {
                try {
                    $job();
                } catch (\Throwable $e) {
                    // One company, or one half of the job, must not stop the other.
                    report($e);
                    $failed = true;
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
