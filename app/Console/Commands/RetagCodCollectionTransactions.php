<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-shot retag for transactions that were written with type='income'
 * but should have been type='cod_collection' (rider's custodial cash
 * pickup on a vendor's behalf, not company revenue).
 *
 * Always runs in --dry-run mode unless --apply is passed. At least one
 * of the four filter flags must be provided; an unbounded retag is
 * refused on purpose.
 *
 * Examples:
 *   php artisan packrs:retag-cod-collection --particulars-like='COD collection%'
 *   php artisan packrs:retag-cod-collection --category=42 --apply
 *   php artisan packrs:retag-cod-collection --source=dms_sync --company=01h... --apply
 */
class RetagCodCollectionTransactions extends Command
{
    protected $signature = 'packrs:retag-cod-collection
        {--company= : Limit to a single company UUID}
        {--category= : Match category_id (UUID) or category name (joined via categories.name)}
        {--source= : Match transactions.source (e.g. dms_sync)}
        {--particulars-like= : SQL LIKE pattern matched against particulars}
        {--apply : Actually write the change. Without this flag the command only reports.}';

    protected $description = 'Retag transactions.type from income to cod_collection for rider COD pickups.';

    public function handle(): int
    {
        $companyId = $this->option('company');
        $categoryRaw = $this->option('category');
        $source = $this->option('source');
        $particularsLike = $this->option('particulars-like');
        $apply = (bool) $this->option('apply');

        if (! $categoryRaw && ! $source && ! $particularsLike) {
            $this->error('Refusing to run with no filter. Pass at least one of --category, --source, or --particulars-like.');

            return self::INVALID;
        }

        $query = DB::table('transactions')->where('type', 'income');

        if ($companyId) {
            $query->where('company_id', $companyId);
        }

        if ($categoryRaw) {
            $categoryId = $this->resolveCategoryId($categoryRaw, $companyId);
            if (! $categoryId) {
                $this->error("Could not resolve category '{$categoryRaw}'".($companyId ? " for company {$companyId}" : '').'.');

                return self::FAILURE;
            }
            $this->line("Resolved category to id: {$categoryId}");
            $query->where('category_id', $categoryId);
        }

        if ($source) {
            $query->where('source', $source);
        }

        if ($particularsLike) {
            $query->where('particulars', 'like', $particularsLike);
        }

        $matchCount = (int) $query->count();
        $totalAmount = (float) $query->sum('amount');

        $this->line('');
        $this->info("Matched rows: {$matchCount}");
        $this->info('Total amount: '.number_format($totalAmount, 2));
        $this->line('');

        if ($matchCount === 0) {
            $this->warn('Nothing to retag.');

            return self::SUCCESS;
        }

        // Show a small sample so the operator can sanity-check the filter
        // before applying.
        $sample = $query->limit(5)->get(['id', 'date', 'particulars', 'payment_method', 'amount', 'source']);
        $this->table(
            ['id', 'date', 'particulars', 'method', 'amount', 'source'],
            $sample->map(fn ($r) => [
                $r->id,
                $r->date,
                mb_substr((string) $r->particulars, 0, 50),
                $r->payment_method,
                number_format((float) $r->amount, 2),
                $r->source,
            ])->all(),
        );

        if (! $apply) {
            $this->warn('Dry run — no changes written. Re-run with --apply to retag.');

            return self::SUCCESS;
        }

        $updated = $query->update(['type' => 'cod_collection']);
        $this->info("Retagged {$updated} rows to type='cod_collection'.");

        return self::SUCCESS;
    }

    private function resolveCategoryId(string $raw, ?string $companyId): ?string
    {
        // Try as exact UUID match first.
        $direct = DB::table('categories')->where('id', $raw)->value('id');
        if ($direct) {
            return $direct;
        }

        // Else look up by name (company-scoped if specified).
        $byName = DB::table('categories')->where('name', $raw);
        if ($companyId) {
            $byName->where('company_id', $companyId);
        }

        return $byName->value('id');
    }
}
