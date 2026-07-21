<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-shot backfill for legacy income transactions created by the old
 * COD cashout flow (pre-commit eac1601) that landed with
 * payment_method = NULL. Without a payment method these rows are
 * invisible to PaymentBalanceService and don't credit any channel,
 * even though the service-charge income was real.
 *
 * Linkage:
 *   transactions.source = 'cod_cashout'
 *   transactions.source_id = cod_cashouts.id
 * so we copy cod_cashouts.payment_method onto the income row.
 *
 * Always runs in --dry-run mode unless --apply is passed.
 *
 * Examples:
 *   php artisan packrs:backfill-cod-income-payment-method
 *   php artisan packrs:backfill-cod-income-payment-method --company=01h... --apply
 */
class BackfillCodIncomePaymentMethod extends Command
{
    protected $signature = 'packrs:backfill-cod-income-payment-method
        {--company= : Limit to a single company UUID}
        {--apply : Actually write the change. Without this flag the command only reports.}';

    protected $description = 'Set payment_method on legacy cod_cashout-sourced income transactions from the linked cashout row.';

    public function handle(): int
    {
        $companyId = $this->option('company');
        $apply = (bool) $this->option('apply');

        $query = DB::table('transactions as t')
            ->join('cod_cashouts as c', 'c.id', '=', 't.source_id')
            ->where('t.type', 'income')
            ->where('t.source', 'cod_cashout')
            ->whereNull('t.payment_method')
            ->whereNotNull('c.payment_method')
            ->where('c.payment_method', '!=', '');

        if ($companyId) {
            $query->where('t.company_id', $companyId);
        }

        $rows = $query
            ->select(
                't.id as txn_id',
                't.company_id',
                't.amount',
                'c.payment_method as cashout_pm',
            )
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No matching rows. Nothing to backfill.');
            return self::SUCCESS;
        }

        // Per-method preview so the operator can sanity-check what's about
        // to move before flipping --apply.
        $byMethod = $rows->groupBy('cashout_pm')->map(fn ($g) => [
            'rows' => $g->count(),
            'sum' => round((float) $g->sum('amount'), 2),
        ]);

        $this->line('Will update ' . $rows->count() . ' transaction(s). Breakdown by target payment_method:');
        foreach ($byMethod as $pm => $stats) {
            $this->line(sprintf('  %-30s %5d rows  %15s', $pm, $stats['rows'], number_format($stats['sum'], 2)));
        }

        if (! $apply) {
            $this->warn('Dry-run only. Re-run with --apply to write the change.');
            return self::SUCCESS;
        }

        // Update in batches keyed by txn_id; cheap UPDATE … FROM isn't
        // portable across MySQL/SQLite so we issue one statement per
        // distinct (target_pm) — still a single round-trip per group.
        $updated = 0;
        foreach ($rows->groupBy('cashout_pm') as $pm => $group) {
            $ids = $group->pluck('txn_id')->all();
            $updated += DB::table('transactions')
                ->whereIn('id', $ids)
                ->update([
                    'payment_method' => $pm,
                    'updated_at' => now(),
                ]);
        }

        $this->info("Backfilled payment_method on {$updated} transaction(s).");
        return self::SUCCESS;
    }
}
