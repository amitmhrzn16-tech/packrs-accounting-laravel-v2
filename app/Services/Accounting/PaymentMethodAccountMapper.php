<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;

/**
 * Resolves "which asset account does this payment hit" given a payment_method
 * string and an optional bank_account_id. Creates a dedicated sub-account
 * under Bank Accounts (1120) for each concrete BankAccount row on first use.
 */
class PaymentMethodAccountMapper
{
    public const CASH_METHODS = ['cash'];

    public function forPayment(Company $company, string $method, ?string $bankAccountId = null): Account
    {
        if (in_array($method, self::CASH_METHODS, true) && ! $bankAccountId) {
            return $this->cashAccount($company);
        }

        if ($bankAccountId) {
            $bank = BankAccount::withoutGlobalScope('company')
                ->where('company_id', $company->id)
                ->where('id', $bankAccountId)
                ->first();

            if ($bank) {
                return $this->accountForBank($company, $bank);
            }
        }

        // Non-cash method without a linked bank_account — fall back to the
        // generic Bank Accounts parent.
        return $this->bankParent($company);
    }

    private function cashAccount(Company $company): Account
    {
        return Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', '1110')
            ->firstOrFail();
    }

    private function bankParent(Company $company): Account
    {
        return Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', '1120')
            ->firstOrFail();
    }

    private function accountForBank(Company $company, BankAccount $bank): Account
    {
        $existing = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('description', 'like', "__bank_account:{$bank->id}%")
            ->first();

        if ($existing) {
            return $existing;
        }

        $parent = $this->bankParent($company);
        $code = $this->nextCodeUnder($company, 1120);
        $nickname = trim(($bank->bank_name ?: '') . ' ' . $bank->account_name) ?: 'Bank Account';

        return Account::create([
            'company_id' => $company->id,
            'code' => (string) $code,
            'name_en' => $nickname,
            'type' => 'asset',
            'subtype' => 'current_asset',
            'normal_balance' => 'debit',
            'parent_id' => $parent->id,
            'currency_id' => $company->base_currency_id,
            'description' => "__bank_account:{$bank->id}",
            'is_control' => true,
            'control_type' => 'bank',
            'is_active' => true,
            'is_system' => false,
        ]);
    }

    private function nextCodeUnder(Company $company, int $parentCode): int
    {
        $from = $parentCode + 1;
        $to = $parentCode + 99;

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

        throw new \RuntimeException("No free bank sub-account code under {$parentCode} for company {$company->id}.");
    }
}
