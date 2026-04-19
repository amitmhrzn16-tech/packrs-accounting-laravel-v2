<?php

namespace App\Http\Requests\Companies;

use App\Models\CompanyModule;
use App\Services\Accounting\ChartOfAccountsTemplates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'pan' => ['nullable', 'string', 'max:50', 'unique:companies,pan'],
            'vat_number' => ['nullable', 'string', 'max:50', 'unique:companies,vat_number'],
            'is_vat_registered' => ['nullable', 'boolean'],
            'base_currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'fiscal_year_start_month' => ['nullable', 'integer', 'between:1,12'],
            'date_preference' => ['nullable', Rule::in(['ad', 'bs', 'both'])],
            'locale' => ['nullable', Rule::in(['en', 'ne'])],
            'rounding_policy' => ['nullable', Rule::in(['round_half_up', 'bankers'])],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'logo_url' => ['nullable', 'url'],

            'template' => ['required', Rule::in(ChartOfAccountsTemplates::TEMPLATES)],
            'modules' => ['nullable', 'array'],
            'modules.*' => [Rule::in(CompanyModule::OPTIONAL_MODULES)],

            'opening_balances' => ['nullable', 'array'],
            'opening_balances.*.account_code' => ['required_with:opening_balances', 'string', 'max:20'],
            'opening_balances.*.amount' => ['required_with:opening_balances', 'numeric', 'min:0'],
            'opening_balance_date' => ['nullable', 'date'],
        ];
    }
}
