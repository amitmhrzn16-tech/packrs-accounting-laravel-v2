<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-shot fix for daily_cash_payments rows whose `payment_method` (or any
 * line within `lines`) references a payment-method key that the company
 * no longer has registered — typically because the seeded default
 * 'fonepay' was renamed to 'fonepay_qr' via settings, but
 * DailyCollectionController kept hardcoding 'fonepay' on every rider
 * fonepay deposit. Those rows are then invisible to
 * PaymentBalanceService::dailyCashSplit() and produce a deeply negative
 * "Available to Transfer" on the Contra Entries page.
 *
 * Always runs in --dry-run mode unless --apply is passed.
 *
 * Examples:
 *   php artisan packrs:normalize-daily-cash-key --company=01h... --from=fonepay --to=fonepay_qr
 *   php artisan packrs:normalize-daily-cash-key --company=01h... --from=fonepay --to=fonepay_qr --apply
 */
class NormalizeDailyCashMethodKey extends Command
{
    protected $signature = 'packrs:normalize-daily-cash-key
        {--company= : Limit to a single company UUID (required for safety)}
        {--from= : Source method key to replace (required, e.g. fonepay)}
        {--to= : Target method key to write (required, e.g. fonepay_qr)}
        {--apply : Actually write the change. Without this flag the command only reports.}';

    protected $description = 'Rewrite payment_method on daily_cash_payments rows and their JSON line items.';

    public function handle(): int
    {
        $companyId = $this->option('company');
        $from = $this->option('from');
        $to = $this->option('to');
        $apply = (bool) $this->option('apply');

        if (! $companyId || ! $from || ! $to) {
            $this->error('--company, --from and --to are all required.');
            return self::INVALID;
        }
        if ($from === $to) {
            $this->error('--from and --to are identical; nothing to do.');
            return self::INVALID;
        }

        // Confirm the target method exists for this company so we don't
        // create yet another orphan key.
        $exists = DB::table('payment_methods')
            ->where('company_id', $companyId)
            ->where('key', $to)
            ->where('is_active', true)
            ->exists();
        if (! $exists) {
            $this->error("Target method key '{$to}' is not registered/active for company {$companyId}.");
            return self::FAILURE;
        }

        $rows = DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->where(function ($q) use ($from) {
                $q->where('payment_method', $from)
                  ->orWhere('lines', 'like', '%"payment_method":"' . $from . '"%');
            })
            ->get();

        $this->line('Matched ' . $rows->count() . " row(s) referencing '{$from}'.");

        $touched = 0;
        $sumAmount = 0.0;
        foreach ($rows as $row) {
            $newPm = $row->payment_method === $from ? $to : $row->payment_method;
            $newLines = $row->lines;
            $changedLines = false;
            if (is_string($row->lines) && $row->lines !== '') {
                $decoded = json_decode($row->lines, true);
                if (is_array($decoded)) {
                    foreach ($decoded as &$line) {
                        if (($line['payment_method'] ?? null) === $from) {
                            $line['payment_method'] = $to;
                            $changedLines = true;
                            $sumAmount += (float) ($line['amount'] ?? 0);
                        }
                    }
                    unset($line);
                    if ($changedLines) {
                        $newLines = json_encode($decoded);
                    }
                }
            }

            if ($newPm === $row->payment_method && ! $changedLines) {
                continue;
            }
            $touched++;

            if ($apply) {
                DB::table('daily_cash_payments')
                    ->where('id', $row->id)
                    ->update([
                        'payment_method' => $newPm,
                        'lines' => $newLines,
                        'updated_at' => now(),
                    ]);
            }
        }

        $verb = $apply ? 'Updated' : 'Would update';
        $this->info("{$verb} {$touched} row(s); approximately " . number_format($sumAmount, 2) . " in matched line items.");
        if (! $apply) {
            $this->warn('Dry-run only. Re-run with --apply to write the change.');
        }
        return self::SUCCESS;
    }
}
