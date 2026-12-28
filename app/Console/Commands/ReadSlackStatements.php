<?php

namespace App\Console\Commands;

use App\Models\MoneyFeed;
use App\Services\MoneyCheck\SlackStatements;
use App\Slack\SlackBotException;
use Illuminate\Console\Command;

/** Looks for new bank statements in Slack. Off for a company until it is switched on. */
class ReadSlackStatements extends Command
{
    protected $signature = 'money:statements';

    protected $description = 'Read bank statements people dropped in the chosen Slack channel';

    public function handle(SlackStatements $slack): int
    {
        foreach (MoneyFeed::with('company')->where('kind', MoneyFeed::SLACK)->where('enabled', true)->get() as $feed) {
            try {
                if (($files = $slack->read($feed)) > 0) {
                    $this->info("{$feed->company_id}: {$files} files.");
                }
            } catch (SlackBotException $e) {
                $feed->update(['note' => $e->getMessage()]);
            } catch (\Throwable $e) {
                report($e);
                $feed->update(['note' => 'The last look at Slack stopped before it was done. It tries again in five minutes.']);
            }
        }

        return self::SUCCESS;
    }
}
