<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('ar.payment.create') ?? false;
    }

    public function rules(): array
    {
        $companyId = app('currentCompany')->id ?? null;

        return [
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'payment_date' => ['required', 'date'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'cheque', 'card', 'online', 'other'])],
            'amount' => ['required', 'numeric', 'min:0.0001'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'exchange_rate' => ['nullable', 'numeric', 'min:0'],
            'bank_account_id' => ['nullable'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string', 'max:1000'],

            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'integer', Rule::exists('invoices', 'id')->where('company_id', $companyId)],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'min:0.0001'],
        ];
    }
}
