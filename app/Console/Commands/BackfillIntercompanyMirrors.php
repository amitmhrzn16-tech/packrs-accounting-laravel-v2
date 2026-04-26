<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BackfillIntercompanyMirrors extends Command
{
    protected $signature = 'intercompany:backfill-mirrors {--dry-run : Show what would happen without writing}';

    protected $description = 'Create the missing counterparty mirror for any intercompany Transaction created before the dual-write patch landed';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $rows = Transaction::where('source', 'intercompany')->orderBy('created_at')->get();
        $byRef = $rows->groupBy(fn ($t) => $t->reference_no ?: '');

        $created = 0;
        $skipped = 0;

        foreach ($rows as $txn) {
            $ref = $txn->reference_no ?: '';
            $partners = $ref !== '' ? $byRef->get($ref, collect()) : collect([$txn]);

            // Already has a paired row → skip.
            if ($ref !== '' && $partners->where('id', '!=', $txn->id)->isNotEmpty()) {
                $skipped++;
                continue;
            }

            // Try to derive the counterparty company name from particulars,
            // formatted "Loan to X: ..." or "Repayment from X: ...".
            $name = null;
            $isLoan = null;
            if (preg_match('/^Loan to ([^:]+?)(?:\s+loan|:)/i', $txn->particulars ?? '', $m)) {
                $name = trim($m[1]);
                $isLoan = true;
            } elseif (preg_match('/^Repayment from ([^:]+?)(?:\s+repayment|:)/i', $txn->particulars ?? '', $m)) {
                $name = trim($m[1]);
                $isLoan = false;
            }

            if (! $name) {
                $this->warn("[{$txn->id}] could not parse counterparty from particulars: {$txn->particulars}");
                $skipped++;
                continue;
            }

            $other = Company::where('name', $name)->first();
            if (! $other) {
                $this->warn("[{$txn->id}] counterparty '{$name}' not found");
                $skipped++;
                continue;
            }

            // Build a shared reference tag so future edits/deletes can find
            // the pair.
            $linkId = (string) Str::uuid();
            $linkRef = $ref !== ''
                ? $ref
                : 'IC-' . substr($linkId, 0, 8);

            $from = Company::find($txn->company_id);

            if ($dry) {
                $this->line("[DRY] would mirror {$txn->id} ({$txn->type}) → {$other->id} as " . ($isLoan ? 'income' : 'expense') . " — link {$linkRef}");
                continue;
            }

            DB::transaction(function () use ($txn, $other, $from, $linkRef, $isLoan) {
                if ($txn->reference_no !== $linkRef) {
                    $txn->forceFill(['reference_no' => $linkRef])->save();
                }

                Transaction::create([
                    'company_id' => $other->id,
                    'type' => $isLoan ? 'income' : 'expense',
                    'amount' => $txn->amount,
                    'date' => $txn->date,
                    'payment_method' => $txn->payment_method,
                    'reference_no' => $linkRef,
                    'particulars' => sprintf(
                        '%s %s',
                        $isLoan ? 'Loan from' : 'Repayment to',
                        optional($from)->name ?? $txn->company_id,
                    ),
                    'source' => 'intercompany',
                    'status' => $txn->status,
                    'created_by_id' => $txn->created_by_id,
                ]);
            });

            $created++;
            $this->info("[{$txn->id}] mirrored → {$other->name} ({$linkRef})");
        }

        $this->newLine();
        $this->info("Created: {$created}  Skipped: {$skipped}");

        return self::SUCCESS;
    }
}
