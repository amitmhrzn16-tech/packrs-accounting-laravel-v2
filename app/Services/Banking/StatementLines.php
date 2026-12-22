<?php

namespace App\Services\Banking;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ImportBatch;

/**
 * Puts statement lines on an account, each once.
 *
 * Statements overlap, and so do bank mails read twice, so a line already on
 * the account is skipped rather than added again.
 */
class StatementLines
{
    /**
     * @param  list<array{date: string, description: ?string, debit: float, credit: float, balance: float}>  $lines
     * @return array{added: int, already_there: int}
     */
    public function add(BankAccount $account, ImportBatch $batch, array $lines): array
    {
        $known = $this->known($account, array_column($lines, 'date'));
        $added = $alreadyThere = 0;

        foreach ($lines as $line) {
            $key = $this->key($line);
            if (($known[$key] ?? 0) > 0) {
                $known[$key]--;
                $alreadyThere++;

                continue;
            }

            BankTransaction::create([
                'company_id' => $account->company_id,
                'import_batch_id' => $batch->id,
                'bank_account_id' => $account->id,
                'is_matched' => false,
            ] + $line);
            $added++;
        }

        $batch->update(['row_count' => $added]);

        return ['added' => $added, 'already_there' => $alreadyThere];
    }

    /**
     * How many times each line of these days is on the account already.
     *
     * Counted rather than flagged: two equal payments on one day are two lines,
     * and uploading them again must find both.
     *
     * @param  list<string>  $days
     * @return array<string, int>
     */
    private function known(BankAccount $account, array $days): array
    {
        if ($days === []) {
            return [];
        }

        return BankTransaction::where('company_id', $account->company_id)
            ->where('bank_account_id', $account->id)
            ->whereDateFrom('date', min($days))
            ->whereDateUpTo('date', max($days))
            ->get(['date', 'description', 'debit', 'credit', 'balance'])
            ->countBy(fn (BankTransaction $line) => $this->key([
                'date' => $line->date->toDateString(), 'description' => $line->description,
                'debit' => $line->debit, 'credit' => $line->credit, 'balance' => $line->balance,
            ]))->all();
    }

    /**
     * What makes a line itself. The balance after it does, when the statement
     * gives one; the wording does not, since the same line reads differently
     * as PDF and as Excel.
     */
    private function key(array $line): string
    {
        $money = array_map(fn ($side) => number_format((float) $line[$side], 2, '.', ''), ['debit', 'credit', 'balance']);

        return implode('|', [$line['date'], ...$money,
            $money[2] === '0.00' ? preg_replace('/\s+/', '', strtolower((string) $line['description'])) : '']);
    }
}
