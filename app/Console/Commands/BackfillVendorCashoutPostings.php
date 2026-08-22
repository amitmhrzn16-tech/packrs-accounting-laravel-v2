<?php

namespace App\Console\Commands;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Transaction;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Illuminate\Console\Command;

/**
 * Post settled cashouts into their vendors' books, and say what changed.
 *
 * The mirror runs on save, so a settlement already on file was posted with
 * whatever rules existed at the time — or not posted at all, if a guard fired.
 * Replaying is the only way to bring existing books up to the current rules.
 *
 * `reflect()` is keyed on the cashout, so this rewrites in place: re-running it
 * is safe, an entry the vendor has approved is left alone, and nothing is ever
 * posted twice.
 *
 *   php artisan vendors:backfill-cashout-postings --dry-run
 *   php artisan vendors:backfill-cashout-postings --company=<courier-uuid>
 */
class BackfillVendorCashoutPostings extends Command
{
    protected $signature = 'vendors:backfill-cashout-postings
        {--company= : Restrict to one courier company id}
        {--dry-run : Report what would change without writing}';

    protected $description = "Replay settled COD cashouts into their vendors' books";

    public function handle(CashoutMirror $mirror): int
    {
        $dry = (bool) $this->option('dry-run');

        $names = Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->pluck('name')
            ->map(fn ($n) => mb_strtolower(trim((string) $n)))
            ->filter()
            ->all();

        if ($names === []) {
            $this->warn('No vendors with a portal.');

            return self::SUCCESS;
        }

        $cashouts = CodCashout::withoutGlobalScopes()
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->get()
            ->filter(fn (CodCashout $c) => in_array(mb_strtolower(trim((string) $c->vendor_name)), $names, true));

        if ($cashouts->isEmpty()) {
            $this->warn('No cashouts belong to a vendor with a portal.');

            return self::SUCCESS;
        }

        $reasons = [];
        $posted = 0;

        foreach ($cashouts as $cashout) {
            $verdict = $mirror->explain($cashout);
            $reasons[$verdict['reason']] = ($reasons[$verdict['reason']] ?? 0) + 1;

            if (! $dry && $verdict['mirrored']) {
                $mirror->reflect($cashout);
            }

            if ($verdict['mirrored']) {
                $posted++;
            }
        }

        $this->info(sprintf(
            '%s %d cashout(s): %d would post, %d would not.',
            $dry ? 'Checked' : 'Replayed',
            $cashouts->count(),
            $posted,
            $cashouts->count() - $posted,
        ));

        arsort($reasons);
        foreach ($reasons as $reason => $count) {
            $this->line(sprintf('  %4d  %s', $count, $reason));
        }

        // The totals a human can check against the COD Cashout page before
        // committing — the point of a dry run is that the numbers are visible
        // while it is still cheap to disagree with them.
        $this->newLine();
        $this->line('Resulting totals per portal:');

        foreach (array_unique($cashouts->pluck('company_id')->all()) as $courierId) {
            foreach (Vendor::withoutGlobalScopes()->where('company_id', $courierId)->whereNotNull('portal_company_id')->get() as $vendor) {
                $portal = Company::find($vendor->portal_company_id);
                if (! $portal) {
                    continue;
                }

                $rows = Transaction::withoutGlobalScopes()
                    ->where('company_id', $portal->id)
                    ->where('source', 'courier_cashout')
                    ->get();

                $this->line(sprintf(
                    '  %-28s income %14s   expense %14s   net %14s',
                    mb_substr($portal->name, 0, 28),
                    number_format((float) $rows->where('type', 'income')->sum('amount'), 2),
                    number_format((float) $rows->where('type', 'expense')->sum('amount'), 2),
                    number_format(
                        (float) $rows->where('type', 'income')->sum('amount')
                        - (float) $rows->where('type', 'expense')->sum('amount'),
                        2,
                    ),
                ));
            }
        }

        if ($dry) {
            $this->newLine();
            $this->comment('Dry run — nothing was written. Totals above are what is already posted.');
        }

        return self::SUCCESS;
    }
}
