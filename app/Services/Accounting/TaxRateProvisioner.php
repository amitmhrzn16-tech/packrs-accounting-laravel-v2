<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\TaxRate;

class TaxRateProvisioner
{
    /**
     * Create the default VAT 13% (Nepal) and a 0% non-VAT rate for a company
     * if they don't already exist. Idempotent.
     */
    public function provisionDefaults(Company $company): void
    {
        $vatOutput = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', '2120')
            ->first();

        $vatInput = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', '1140')
            ->first();

        TaxRate::updateOrCreate(
            ['company_id' => $company->id, 'name' => 'VAT 13%'],
            [
                'rate' => '13',
                'type' => 'both',
                'payable_account_id' => $vatOutput?->id,
                'receivable_account_id' => $vatInput?->id,
                'is_default' => (bool) $company->is_vat_registered,
                'is_system' => true,
                'is_active' => true,
            ],
        );

        TaxRate::updateOrCreate(
            ['company_id' => $company->id, 'name' => 'No VAT'],
            [
                'rate' => '0',
                'type' => 'both',
                'is_default' => ! $company->is_vat_registered,
                'is_system' => true,
                'is_active' => true,
            ],
        );
    }
}
