<?php

namespace App\Http\Requests\Companies;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCompanySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings.company.edit') ?? false;
    }

    public function rules(): array
    {
        $companyId = $this->route('id') ?? $this->route('companyId');

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pan' => ['sometimes', 'nullable', 'string', 'max:50', Rule::unique('companies', 'pan')->ignore($companyId)],
            'vat_number' => ['sometimes', 'nullable', 'string', 'max:50', Rule::unique('companies', 'vat_number')->ignore($companyId)],
            'is_vat_registered' => ['sometimes', 'boolean'],
            'base_currency_id' => ['sometimes', 'integer', 'exists:currencies,id'],
            'fiscal_year_start_month' => ['sometimes', 'integer', 'between:1,12'],
            'date_preference' => ['sometimes', Rule::in(['ad', 'bs', 'both'])],
            'locale' => ['sometimes', Rule::in(['en', 'ne'])],
            'rounding_policy' => ['sometimes', Rule::in(['round_half_up', 'bankers'])],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address' => ['sometimes', 'nullable', 'string'],
            'logo_url' => ['sometimes', 'nullable', 'url'],
            'is_archived' => ['sometimes', 'boolean'],
        ];
    }
}
