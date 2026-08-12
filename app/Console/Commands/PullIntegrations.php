<?php

namespace App\Console\Commands;

use App\Models\IntegrationConnection;
use App\Services\Integrations\IntegrationSync;
use Illuminate\Console\Command;

/**
 * Fetches from every connection that has pull switched on.
 *
 * Push keeps the partner current the moment something changes here. Pull is the
 * other half: changes made on their side, and anything a failed push dropped on
 * the floor. Without it the two systems agree only while every request succeeds.
 */
class PullIntegrations extends Command
{
    protected $signature = 'integrations:pull {--company= : Limit to one company id} {--connection= : Limit to one connection id}';

    protected $description = 'Pull records from every active integration connection that has pull enabled';

    public function handle(IntegrationSync $sync): int
    {
        $query = IntegrationConnection::query()
            ->where('is_active', true)
            ->where('pull_enabled', true);

        if ($companyId = $this->option('company')) {
            $query->where('company_id', $companyId);
        }

        if ($connectionId = $this->option('connection')) {
            $query->where('id', $connectionId);
        }

        $connections = $query->get();

        if ($connections->isEmpty()) {
            $this->info('No connections with pull enabled.');

            return self::SUCCESS;
        }

        foreach ($connections as $connection) {
            // One bad partner must not stop the others from syncing.
            try {
                $result = $sync->pull($connection);
                $this->info("{$connection->name}: pulled {$result['pulled']}, failed {$result['failed']}");
            } catch (\Throwable $e) {
                $this->error("{$connection->name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
