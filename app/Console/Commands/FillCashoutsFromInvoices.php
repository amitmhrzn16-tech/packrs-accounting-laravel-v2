<?php

namespace App\Console\Commands;

use App\Models\CashoutInvoiceSetting;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Pending cashouts for new DMS invoices, once an hour in the day or when
 * somebody presses Read now. Off for a company until it is switched on.
 */
class FillCashoutsFromInvoices extends Command
{
    private const EVERY_MINUTES = 60;

    /** After a failure, so a panel that is down is not asked every minute. */
    private const RETRY_MINUTES = 10;

    protected $signature = 'dms:fill-cashouts';

    protected $description = 'Make a pending COD cashout for each new DMS invoice';

    public function handle(CashoutsFromInvoices $filler): int
    {
        if (! config('services.dms.live_sync')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false).');

            return self::SUCCESS;
        }

        foreach (CashoutInvoiceSetting::with('company')->where('enabled', true)->get() as $setting) {
            if ($this->due($setting)) {
                $this->read($filler, $setting);
            }
        }

        return self::SUCCESS;
    }

    private function due(CashoutInvoiceSetting $s): bool
    {
        if ($s->requested_at !== null) {
            return true;
        }
        $hour = $s->company->now()->hour;
        if ($hour < 9 || $hour > 21 || $s->last_tried_at?->gt(now()->subMinutes(self::RETRY_MINUTES))) {
            return false;
        }

        return $s->last_read_at === null || $s->last_read_at->lte(now()->subMinutes(self::EVERY_MINUTES));
    }

    private function read(CashoutsFromInvoices $filler, CashoutInvoiceSetting $setting): void
    {
        // Taken off first, so one press is one reading even when it fails.
        $setting->update(['requested_at' => null, 'last_tried_at' => now()]);

        try {
            $did = $filler->run($setting);
            $setting->update(['last_read_at' => now(), 'note' => null]);
            $this->info("{$setting->company_id}: {$did['read']} read, {$did['made']} made, {$did['updated']} updated.");
        } catch (\Throwable $e) {
            report($e);
            $setting->update(['note' => mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'The DMS invoices could not be read.', 0, 500)]);
            $this->error("{$setting->company_id}: {$e->getMessage()}");
        }
    }
}
