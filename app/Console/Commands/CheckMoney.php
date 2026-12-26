<?php

namespace App\Console\Commands;

use App\Models\MoneyCheckSetting;
use App\Services\MoneyCheck\MoneyCheck;
use Illuminate\Console\Command;

/** The nightly money check, or one somebody asked for. Off for a company until it is switched on. */
class CheckMoney extends Command
{
    /** On the company's clock. Riders have handed in by then, and the office has gone home. */
    private const HOUR = 21;

    /** After a failure, so it is not tried every minute. */
    private const RETRY_MINUTES = 20;

    protected $signature = 'money:check';

    protected $description = 'Compare the DMS, riders\' entries, Fonepay and the bank, and list what does not agree';

    public function handle(MoneyCheck $check): int
    {
        foreach (MoneyCheckSetting::with('company')->where('enabled', true)->get() as $setting) {
            if (! $this->due($setting)) {
                continue;
            }
            // Taken off first, so one press is one check even when it fails.
            $setting->update(['requested_at' => null, 'last_tried_at' => now()]);

            try {
                $did = $check->run($setting);
                $this->info("{$setting->company_id}: {$did['open']} open, {$did['new']} new, {$did['cleared']} cleared.");
            } catch (\Throwable $e) {
                report($e);
                $setting->update(['note' => 'The last check stopped before it was done. The list is from the one before.']);
                $this->error("{$setting->company_id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function due(MoneyCheckSetting $s): bool
    {
        if ($s->requested_at !== null) {
            return true;
        }
        $now = $s->company->now();
        if ($now->hour < self::HOUR || $s->last_tried_at?->gt(now()->subMinutes(self::RETRY_MINUTES))) {
            return false;
        }

        // Once a night. One somebody asked for in the afternoon does not stand in for it.
        return $s->last_run_at === null
            || $s->last_run_at->lt($now->copy()->setTime(self::HOUR, 0));
    }
}
