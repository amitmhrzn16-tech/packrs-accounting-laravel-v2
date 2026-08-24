<?php

namespace App\Services\Accounting;

use App\Exceptions\Accounting\PostingException;
use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

/**
 * Turns a map of {account_id: amount} into a single balanced "Opening Balances"
 * journal entry. Amounts are signed against each account's normal balance —
 * positive = debit side for assets/expenses, credit side for liabilities/
 * equity/income. The balancing counterpart goes to account 3100 (Owner's
 * Capital) or 3200 (Retained Earnings) if 3100 is missing.
 */
class OpeningBalanceService
{
    public function __construct(private readonly PostingService $posting) {}

    /**
     * @param  array<array-key, array{account_id:int, amount:string}>  $entries
     */
    public function postOpeningBalances(
        Company $company,
        CarbonInterface $asOf,
        array $entries,
        ?User $by = null,
    ): ?int {
        $entries = array_values(array_filter($entries, fn ($e) => BigDecimal::of((string) ($e['amount'] ?? '0'))->isGreaterThan(0)));

        if (empty($entries)) {
            return null;
        }

        $accounts = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereIn('id', array_map(fn ($e) => (int) $e['account_id'], $entries))
            ->get()
            ->keyBy('id');

        $lines = [];
        $counterAssetSide = BigDecimal::zero();
        $counterLiabSide = BigDecimal::zero();

        foreach ($entries as $e) {
            $account = $accounts[$e['account_id']] ?? null;
            if (! $account) {
                throw PostingException::accountNotFound((int) $e['account_id']);
            }

            $amount = BigDecimal::of((string) $e['amount'])->toScale(4, RoundingMode::HALF_UP);

            if ($account->normal_balance === 'debit') {
                $lines[] = new JournalLineDraft(accountId: $account->id, debit: (string) $amount, memo: 'Opening balance');
                $counterAssetSide = $counterAssetSide->plus($amount);
            } else {
                $lines[] = new JournalLineDraft(accountId: $account->id, credit: (string) $amount, memo: 'Opening balance');
                $counterLiabSide = $counterLiabSide->plus($amount);
            }
        }

        $net = $counterAssetSide->minus($counterLiabSide);

        if (! $net->isZero()) {
            $counterAccount = $this->resolveCounterAccount($company);

            if ($net->isPositive()) {
                // Assets exceed liab+equity: credit the equity counterpart.
                $lines[] = new JournalLineDraft(accountId: $counterAccount->id, credit: (string) $net, memo: 'Opening balance (equity counter)');
            } else {
                // Liabilities/equity exceed assets: debit the equity counterpart.
                $lines[] = new JournalLineDraft(accountId: $counterAccount->id, debit: (string) $net->abs(), memo: 'Opening balance (equity counter)');
            }
        }

        $entry = $this->posting->post(
            company: $company,
            entryDate: $asOf,
            currencyId: $company->base_currency_id,
            exchangeRate: '1',
            lines: $lines,
            memo: "Opening balances as of {$asOf->toDateString()}",
            sourceType: 'OpeningBalance',
            createdBy: $by,
        );

        return $entry->id;
    }

    private function resolveCounterAccount(Company $company): Account
    {
        $candidate = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereIn('code', ['3100', '3200'])
            ->orderByRaw("CASE code WHEN '3100' THEN 1 WHEN '3200' THEN 2 END")
            ->first();

        if (! $candidate) {
            throw new \RuntimeException('Company has no equity account (3100 or 3200) to balance opening entries against.');
        }

        return $candidate;
    }
}
