<?php

namespace App\Console\Commands;

use App\Models\IntegrationConnection;
use App\Services\Vendors\VendorShopPuller;
use Illuminate\Console\Command;

/**
 * Reads every vendor shop that has been switched on for pulling.
 *
 * Scheduled hourly (routes/console.php). A connection with no shop token does
 * one indexed query and nothing else, so there is nothing to gate on env — the
 * work exists because somebody configured a connection, not because a global
 * switch is on.
 *
 * Examples:
 *   php artisan vendor-shop:pull
 *   php artisan vendor-shop:pull --days=180 --dataset=purchases --dataset=stock
 *   php artisan vendor-shop:pull --connection=<id> --days=1
 *   php artisan vendor-shop:pull --dry-run
 */
class PullVendorShopData extends Command
{
    protected $signature = 'vendor-shop:pull
        {--connection= : Only this connection id}
        {--company= : Only connections for this company}
        {--days= : How far back to read the dated sets (default 30)}
        {--dataset=* : Limit to these datasets (orders, purchases, suppliers, stock, journals, trial_balance)}
        {--dry-run : List what would be read, and why anything is being skipped}';

    protected $description = 'Pull orders, purchases, suppliers, stock and ledger data from vendor shop systems.';

    public function handle(VendorShopPuller $puller): int
    {
        $only = array_values(array_filter((array) $this->option('dataset')));

        foreach ($only as $dataset) {
            if (! in_array($dataset, VendorShopPuller::DATASETS, true)) {
                $this->error("Unknown dataset '{$dataset}'. Known: ".implode(', ', VendorShopPuller::DATASETS));

                return self::INVALID;
            }
        }

        $connections = IntegrationConnection::query()
            ->where('shop_pull_enabled', true)
            ->when($this->option('connection'), fn ($q, $id) => $q->where('id', $id))
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->with('vendor:id,name')
            ->orderBy('name')
            ->get();

        if ($connections->isEmpty()) {
            $this->info('No connection has shop pull switched on.');

            return self::SUCCESS;
        }

        $days = $this->option('days') !== null ? (int) $this->option('days') : null;
        $rows = [];
        $failed = 0;

        foreach ($connections as $connection) {
            $label = $connection->name.($connection->vendor ? " ({$connection->vendor->name})" : '');

            // Said out loud rather than skipped in silence: an inactive
            // connection and a connection with a dead token look identical from
            // the outside, and the second one is the one somebody must fix.
            if ($reason = $puller->refusal($connection)) {
                $rows[] = [$label, '—', 'skipped', $reason];

                continue;
            }

            if ($this->option('dry-run')) {
                $rows[] = [
                    $label,
                    implode(', ', $puller->datasetsFor($connection, $only ?: null)),
                    'would pull',
                    $puller->url($connection, VendorShopPuller::DATASET_ORDERS),
                ];

                continue;
            }

            $result = $puller->pull($connection, $days, $only ?: null);
            $failed += $result['failed'];

            $summary = [];
            foreach ($result['datasets'] as $dataset => $count) {
                $summary[] = "{$dataset}: {$count}";
            }

            $rows[] = [
                $label,
                $summary === [] ? '—' : implode(', ', $summary),
                $result['failed'] > 0 ? "{$result['failed']} failed" : 'ok',
                $result['message'] ?? '',
            ];
        }

        $this->table(['Connection', 'Records', 'Status', 'Note'], $rows);

        // A partner being down is not this command failing. The event log
        // carries the detail, and a non-zero exit would page somebody every
        // time one shop of twenty was restarting.
        if ($failed > 0) {
            $this->warn("{$failed} dataset(s) failed — see the connection's event log.");
        }

        return self::SUCCESS;
    }
}
