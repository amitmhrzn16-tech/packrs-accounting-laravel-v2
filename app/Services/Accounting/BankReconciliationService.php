<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Matches imported bank statement lines to ledger journal lines on the
 * corresponding cash/bank account. Computes book balance on demand so the
 * reconciliation record can be closed when the difference is zero.
 */
class BankReconciliationService
{
    public function match(BankTransaction $bankLine, JournalLine $journalLine, ?User $by = null): BankTransaction
    {
        if ($bankLine->matched_journal_line_id) {
            throw new \RuntimeException('Bank line already matched.');
        }

        $bankLine->matched_journal_line_id = $journalLine->id;
        $bankLine->is_matched = true;
        $bankLine->matched_at = now();
        $bankLine->save();

        return $bankLine;
    }

    public function unmatch(BankTransaction $bankLine): BankTransaction
    {
        $bankLine->matched_journal_line_id = null;
        $bankLine->is_matched = false;
        $bankLine->matched_at = null;
        $bankLine->save();

        return $bankLine;
    }

    public function bookBalance(Company $company, BankAccount $bankAccount, CarbonInterface $asOf): BigDecimal
    {
        $accountId = $this->accountIdForBank($company, $bankAccount);
        if (! $accountId) {
            return BigDecimal::zero();
        }

        $row = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->where('je.is_reversed', false)
            ->where('jl.account_id', $accountId)
            ->whereDate('je.entry_date', '<=', $asOf->toDateString())
            ->selectRaw('COALESCE(SUM(jl.debit_base), 0) as d, COALESCE(SUM(jl.credit_base), 0) as c')
            ->first();

        $opening = BigDecimal::of((string) ($bankAccount->opening_balance ?? '0'));

        return $opening
            ->plus((string) ($row?->d ?? '0'))
            ->minus((string) ($row?->c ?? '0'));
    }

    public function createReconciliation(
        Company $company,
        BankAccount $bankAccount,
        CarbonInterface $asOf,
        string $statementBalance,
    ): BankReconciliation {
        $book = $this->bookBalance($company, $bankAccount, $asOf);
        $difference = BigDecimal::of($statementBalance)->minus($book)->toScale(4, RoundingMode::HALF_UP);

        return BankReconciliation::create([
            'company_id' => $company->id,
            'bank_account_id' => $bankAccount->id,
            'reconciliation_date' => $asOf->toDateString(),
            'statement_balance' => $statementBalance,
            'book_balance' => (string) $book->toScale(4, RoundingMode::HALF_UP),
            'difference' => (string) $difference,
            'status' => 'pending',
        ]);
    }

    public function complete(BankReconciliation $recon, ?User $by = null, ?string $notes = null): BankReconciliation
    {
        $diff = BigDecimal::of((string) $recon->difference);
        if (! $diff->isZero()) {
            throw new \RuntimeException("Cannot close reconciliation while difference = {$diff}.");
        }
        $recon->status = 'completed';
        $recon->completed_at = now();
        $recon->completed_by = $by?->id;
        if ($notes !== null) {
            $recon->notes = $notes;
        }
        $recon->save();

        return $recon;
    }

    private function accountIdForBank(Company $company, BankAccount $bankAccount): ?int
    {
        $account = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('description', 'like', "__bank_account:{$bankAccount->id}%")
            ->first();

        return $account?->id;
    }
}
