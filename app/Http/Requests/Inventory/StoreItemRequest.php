<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('inventory.item.create') ?? false;
    }

    public function rules(): array
    {
        $companyId = app('currentCompany')->id ?? null;

        // Shared by store and update. On update the row being edited has to be
        // ignored, or saving an item without renaming its code fails its own
        // uniqueness check.
        $itemId = $this->route('itemId');

        return [
            'code' => [
                'required', 'string', 'max:40',
                Rule::unique('items', 'code')
                    ->where('company_id', $companyId)
                    ->ignore($itemId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['required', Rule::in(['inventory', 'non_inventory', 'service'])],
            'unit_of_measure' => ['nullable', 'string', 'max:20'],
            'default_sales_price' => ['nullable', 'numeric', 'min:0'],
            'default_purchase_price' => ['nullable', 'numeric', 'min:0'],
            'sales_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'purchase_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'inventory_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'cogs_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'tax_rate_id' => ['nullable', 'integer', Rule::exists('tax_rates', 'id')->where('company_id', $companyId)],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
