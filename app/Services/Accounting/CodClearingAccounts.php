<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Company;

/**
 * The two accounts COD passes through between the customer and the vendor.
 *
 *  - COD Held by Riders (asset, 1310): a rider delivered a parcel and holds the
 *    customer's cash. Goes up when the DMS shows the delivery, down when the
 *    rider hands the cash in. Its balance per rider is cash still with riders.
 *  - COD Payable to Vendors (liability, 2150): the same money, owed onward to
 *    the vendor until the COD cash-out pays it.
 *
 * Found by a marker in the description rather than by code, so a company that
 * already uses 1310 or 2150 for something else keeps it and gets the next free
 * code instead. Created on first use.
 */
class CodClearingAccounts
{
    private const WITH_RIDERS = '__dms:cod_held_by_riders';

    private const PAYABLE_TO_VENDORS = '__dms:cod_payable_to_vendors';

    public function heldByRiders(Company $company): Account
    {
        return $this->find($company, self::WITH_RIDERS) ?? $this->create(
            $company,
            marker: self::WITH_RIDERS,
            preferredCode: 1310,
            parentCode: '1100',
            name: 'COD Held by Riders',
            type: 'asset',
            subtype: 'current_asset',
        );
    }

    public function payableToVendors(Company $company): Account
    {
        return $this->find($company, self::PAYABLE_TO_VENDORS) ?? $this->create(
            $company,
            marker: self::PAYABLE_TO_VENDORS,
            preferredCode: 2150,
            parentCode: '2100',
            name: 'COD Payable to Vendors',
            type: 'liability',
            subtype: 'current_liability',
        );
    }

    private function find(Company $company, string $marker): ?Account
    {
        return Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('description', 'like', $marker.'%')
            ->first();
    }

    private function create(
        Company $company,
        string $marker,
        int $preferredCode,
        string $parentCode,
        string $name,
        string $type,
        string $subtype,
    ): Account {
        $parent = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', $parentCode)
            ->first();

        return Account::create([
            'company_id' => $company->id,
            'code' => (string) $this->freeCode($company, $preferredCode),
            'name_en' => $name,
            'type' => $type,
            'subtype' => $subtype,
            'normal_balance' => $type === 'asset' ? 'debit' : 'credit',
            'parent_id' => $parent?->id,
            'currency_id' => $company->base_currency_id,
            'description' => $marker.' Created by the DMS rider sync.',
            'is_active' => true,
            'is_system' => false,
            'is_control' => false,
        ]);
    }

    private function freeCode(Company $company, int $preferred): int
    {
        $taken = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereBetween('code', [(string) $preferred, (string) ($preferred + 89)])
            ->pluck('code')
            ->map(fn ($c) => (int) $c)
            ->all();

        for ($code = $preferred; $code < $preferred + 90; $code++) {
            if (! in_array($code, $taken, true)) {
                return $code;
            }
        }

        throw new \RuntimeException("No free account code near {$preferred} for company {$company->id}.");
    }
}
