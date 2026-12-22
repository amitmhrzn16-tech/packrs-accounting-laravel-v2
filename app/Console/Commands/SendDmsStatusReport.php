<?php

namespace App\Console\Commands;

use App\Services\Dms\StatusReport\StatusReportRunner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * The 10 AM and 6 PM DMS status report to Slack.
 *
 * Runs every minute and does nothing unless a report is due, was asked for,
 * or failed a few minutes ago. See StatusReportRunner.
 */
class SendDmsStatusReport extends Command
{
    protected $signature = 'dms:status-report';

    protected $description = 'Post the DMS status report to Slack when it is due';

    public function handle(StatusReportRunner $runner): int
    {
        $now = CarbonImmutable::now();
        $runner->schedule($now);

        foreach ($runner->work($now) as $run) {
            $this->info("{$run->slot_at->toIso8601String()}: {$run->status}".($run->note ? " ({$run->note})" : ''));
        }

        return self::SUCCESS;
    }
}
