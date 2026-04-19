<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('inventory.adjustment.create') ?? false;
    }

    public function rules(): array
    {
        $companyId = app('currentCompany')->id ?? null;

        return [
            'item_id' => ['required', 'integer', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'direction' => ['required', Rule::in(['inbound', 'outbound'])],
            'qty' => ['required', 'numeric', 'min:0.0001'],
            'unit_cost' => ['required_if:direction,inbound', 'numeric', 'min:0'],
            'date' => ['required', 'date'],
            'memo' => ['nullable', 'string', 'max:255'],
            'post_journal' => ['nullable', 'boolean'],
        ];
    }
}
