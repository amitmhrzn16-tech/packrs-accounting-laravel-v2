<?php

namespace App\Services\Accounting;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\ImportBatch;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Accepts a pre-parsed list of statement lines and writes them into
 * bank_transactions wrapped in an ImportBatch. The CSV parser itself lives
 * outside this service (caller's concern).
 *
 * Each line: ['date' => '2026-06-01', 'description' => 'Coffee', 'debit' => '0', 'credit' => '150', 'balance' => '1000']
 * Convention: debit = money leaving the bank, credit = money entering.
 */
class BankStatementImporter
{
    /**
     * @param  array<int, array{date:string, description?:string, debit?:string, credit?:string, balance?:string}>  $lines
     */
    public function import(
        Company $company,
        BankAccount $bankAccount,
        array $lines,
        ?User $by = null,
        ?string $fileName = null,
    ): ImportBatch {
        return DB::transaction(function () use ($company, $bankAccount, $lines, $by, $fileName) {
            $batch = ImportBatch::create([
                'company_id' => $company->id,
                'file_name' => $fileName ?? 'manual-upload.json',
                'file_type' => 'json',
                'file_url' => null,
                'row_count' => count($lines),
                'imported_at' => now(),
                'imported_by' => $by?->id,
            ]);

            foreach ($lines as $line) {
                BankTransaction::create([
                    'company_id' => $company->id,
                    'import_batch_id' => $batch->id,
                    'bank_account_id' => $bankAccount->id,
                    'date' => $line['date'],
                    'description' => $line['description'] ?? null,
                    'debit' => (string) ($line['debit'] ?? '0'),
                    'credit' => (string) ($line['credit'] ?? '0'),
                    'balance' => (string) ($line['balance'] ?? '0'),
                    'is_matched' => false,
                ]);
            }

            return $batch->fresh();
        });
    }
}
