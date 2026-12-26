<?php

namespace App\Console\Commands;

use App\Models\CashoutInvoiceSetting;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\Invoices\InvoiceMaker;
use App\Services\Dms\Invoices\UsualInvoiceDays;
use App\Services\Dms\Invoices\VendorBills;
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

    public function handle(CashoutsFromInvoices $filler, VendorBills $bills, UsualInvoiceDays $days, InvoiceMaker $maker): int
    {
        if (! config('services.dms.live_sync')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false).');

            return self::SUCCESS;
        }

        foreach (CashoutInvoiceSetting::with('company')->where('enabled', true)->get() as $setting) {
            if ($this->due($setting)) {
                $reported = $this->read($filler, $bills, $setting);
                $this->learn($days, $setting);
                // After both, because it reads the vendors that those two say are due.
                if ($reported && $setting->making_enabled) {
                    $this->readDue($maker, $setting);
                }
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

    /** @return bool whether the COD report was read too */
    private function read(CashoutsFromInvoices $filler, VendorBills $bills, CashoutInvoiceSetting $setting): bool
    {
        // Taken off first, so one press is one reading even when it fails.
        $asked = $setting->requested_at !== null;
        $setting->update(['requested_at' => null, 'last_tried_at' => now()]);

        try {
            // The bills' own part is once a day. Tried once, so a failure waits for tomorrow or Read now.
            $daily = $asked || ! $setting->bills_tried_at?->isSameDay(now());
            $did = $filler->run($setting, $daily && $setting->bills_enabled);
            $setting->update(['last_read_at' => now(), 'note' => null]);
            $this->info("{$setting->company_id}: {$did['read']} read, {$did['made']} made, {$did['updated']} updated.");
            // The COD report also says which vendors have parcels to invoice.
            if ($daily && ($setting->bills_enabled || $setting->making_enabled)) {
                return $this->report($bills, $setting);
            }
        } catch (\Throwable $e) {
            report($e);
            $setting->update(['note' => mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'The DMS invoices could not be read.', 0, 500)]);
            $this->error("{$setting->company_id}: {$e->getMessage()}");
        }

        return false;
    }

    /** The parcels waiting at the vendors due now. Without it the list still has the COD report's counts. */
    private function readDue(InvoiceMaker $maker, CashoutInvoiceSetting $setting): void
    {
        try {
            $this->info("{$setting->company_id}: {$maker->readDue($setting)} vendors due read.");
        } catch (\Throwable $e) {
            report($e);
            $this->error("{$setting->company_id}: {$e->getMessage()}");
        }
    }

    /** The vendors' payment days, once a week. Its failure stops nothing else and is tried again tomorrow. */
    private function learn(UsualInvoiceDays $days, CashoutInvoiceSetting $setting): void
    {
        if (! $days->due($setting)) {
            return;
        }
        try {
            $this->info("{$setting->company_id}: {$days->learn($setting)} vendors with usual days.");
        } catch (\Throwable $e) {
            report($e);
            $this->error("{$setting->company_id}: {$e->getMessage()}");
        }
    }

    /** The COD report the bills are held against. Without it they still work, so its failure stays its own. */
    private function report(VendorBills $bills, CashoutInvoiceSetting $setting): bool
    {
        $setting->update(['bills_tried_at' => now()]);
        try {
            $bills->readReport($setting);
            $setting->update(['bills_note' => null]);

            return true;
        } catch (\Throwable $e) {
            report($e);
            $setting->update(['bills_note' => mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'The COD report could not be read.', 0, 500)]);

            return false;
        }
    }
}
