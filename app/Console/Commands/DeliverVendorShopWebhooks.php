<?php

namespace App\Console\Commands;

use App\Models\VendorShopWebhookDelivery;
use App\Services\Vendors\VendorShopWebhookNotifier;
use Illuminate\Console\Command;

/**
 * Sends whatever the outbox owes vendor shops.
 *
 * Scheduled every five minutes (routes/console.php). Every company with no
 * webhook-enabled connection makes this one indexed query and nothing else, so
 * there is nothing to gate on env — the work is created by connections somebody
 * configured, not by a global switch.
 *
 * Examples:
 *   php artisan vendor-shop:deliver-webhooks
 *   php artisan vendor-shop:deliver-webhooks --dry-run
 *   php artisan vendor-shop:deliver-webhooks --limit=50
 *   php artisan vendor-shop:deliver-webhooks --retry-dead   # after fixing a URL
 */
class DeliverVendorShopWebhooks extends Command
{
    protected $signature = 'vendor-shop:deliver-webhooks
        {--limit=200 : Most notifications to send in one run}
        {--connection= : Only this connection id}
        {--retry-dead : Put exhausted rows back in the queue first}
        {--dry-run : List what would be sent without sending it}';

    protected $description = 'Deliver queued package and settlement notifications to vendor shop systems.';

    public function handle(VendorShopWebhookNotifier $notifier): int
    {
        if ($this->option('retry-dead')) {
            // Deliberately manual. A dead row is dead because six attempts over
            // a day failed, which is a wrong URL or a wrong secret — retrying
            // on a schedule would just hide that until somebody noticed the
            // shop's ledger was short.
            $revived = VendorShopWebhookDelivery::where('status', VendorShopWebhookDelivery::STATUS_DEAD)
                ->when($this->option('connection'), fn ($q, $id) => $q->where('connection_id', $id))
                ->update([
                    'status' => VendorShopWebhookDelivery::STATUS_PENDING,
                    'attempts' => 0,
                    'next_attempt_at' => null,
                ]);

            $this->info("Requeued {$revived} exhausted notification(s).");
        }

        $due = VendorShopWebhookDelivery::query()
            ->due()
            ->when($this->option('connection'), fn ($q, $id) => $q->where('connection_id', $id))
            ->with('connection.company:id,name')
            ->orderBy('created_at')
            ->limit((int) $this->option('limit'))
            ->get();

        if ($due->isEmpty()) {
            $this->info('Nothing due.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(
                ['Event', 'Subject', 'Attempts', 'Connection'],
                $due->map(fn (VendorShopWebhookDelivery $d) => [
                    $d->event,
                    "{$d->subject_type}:{$d->subject_id}",
                    $d->attempts,
                    $d->connection?->name ?? '(deleted)',
                ])->all(),
            );

            $this->info("{$due->count()} notification(s) would be sent.");

            return self::SUCCESS;
        }

        $sent = 0;
        foreach ($due as $delivery) {
            if ($notifier->deliver($delivery)) {
                $sent++;
            }
        }

        $failed = $due->count() - $sent;
        $this->info("Sent {$sent}/{$due->count()} notification(s).");

        if ($failed > 0) {
            // Not a failure exit code: a shop being down is expected and the
            // rows are already scheduled to retry. A non-zero status here would
            // page somebody every five minutes through an outage they can't fix.
            $this->warn("{$failed} will be retried — see the connection's event log.");
        }

        return self::SUCCESS;
    }
}
