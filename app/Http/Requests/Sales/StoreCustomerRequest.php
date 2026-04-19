<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('ar.customer.create') ?? false;
    }

    public function rules(): array
    {
        $companyId = app('currentCompany')->id ?? null;

        return [
            'code' => ['required', 'string', 'max:40', Rule::unique('customers', 'code')->where('company_id', $companyId)],
            'name' => ['required', 'string', 'max:255'],
            'pan' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'currency_id' => ['nullable', 'integer', 'exists:currencies,id'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'tax_treatment' => ['nullable', Rule::in(['vat', 'non_vat', 'exempt'])],
            'default_ar_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'notes' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
