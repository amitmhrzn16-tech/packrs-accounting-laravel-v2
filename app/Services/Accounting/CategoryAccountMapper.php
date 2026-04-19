<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Category;
use App\Models\Company;

/**
 * Maps legacy categories (income/expense free-form) onto real Chart-of-Accounts
 * rows, lazily creating per-category accounts under the Operating Revenue or
 * Operating Expense parent. Idempotent — subsequent calls for the same
 * category return the same account.
 *
 * Code ranges reserved for migrated categories:
 *   income  -> 4500..4899
 *   expense -> 6901..6999 (6900 "Miscellaneous Expense" already taken)
 */
class CategoryAccountMapper
{
    private array $cache = [];

    public function forTransaction(Company $company, string $type, ?string $categoryId): Account
    {
        $isIncome = $type === 'income';

        if (! $categoryId) {
            return $this->fallback($company, $isIncome);
        }

        $key = $company->id . ':' . $categoryId;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $category = Category::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('id', $categoryId)
            ->first();

        if (! $category) {
            return $this->cache[$key] = $this->fallback($company, $isIncome);
        }

        $existing = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('description', 'like', "__migrated_from_category:{$categoryId}%")
            ->first();

        if ($existing) {
            return $this->cache[$key] = $existing;
        }

        $parent = $this->parentAccount($company, $isIncome);
        $code = $this->nextCodeInRange($company, $isIncome ? 4500 : 6901, $isIncome ? 4899 : 6999);

        $account = Account::create([
            'company_id' => $company->id,
            'code' => (string) $code,
            'name_en' => $category->name,
            'type' => $isIncome ? 'income' : 'expense',
            'subtype' => $isIncome ? 'operating_revenue' : 'operating_expense',
            'normal_balance' => $isIncome ? 'credit' : 'debit',
            'parent_id' => $parent->id,
            'currency_id' => $company->base_currency_id,
            'description' => "__migrated_from_category:{$categoryId}",
            'is_active' => true,
            'is_system' => false,
        ]);

        return $this->cache[$key] = $account;
    }

    private function parentAccount(Company $company, bool $isIncome): Account
    {
        $code = $isIncome ? '4000' : '6000';

        return Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    private function fallback(Company $company, bool $isIncome): Account
    {
        $code = $isIncome ? '4900' : '6900';
        $account = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->first();

        if ($account) {
            return $account;
        }

        // Extreme fallback if template didn't include one.
        return $this->parentAccount($company, $isIncome);
    }

    private function nextCodeInRange(Company $company, int $from, int $to): int
    {
        $taken = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereBetween('code', [(string) $from, (string) $to])
            ->pluck('code')
            ->map(fn ($c) => (int) $c)
            ->all();

        for ($i = $from; $i <= $to; $i++) {
            if (! in_array($i, $taken, true)) {
                return $i;
            }
        }

        throw new \RuntimeException("No free account code in range {$from}..{$to} for company {$company->id}.");
    }
}
