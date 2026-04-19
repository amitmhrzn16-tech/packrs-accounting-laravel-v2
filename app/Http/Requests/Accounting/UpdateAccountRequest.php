<?php

namespace App\Http\Requests\Accounting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('gl.account.edit') ?? false;
    }

    public function rules(): array
    {
        $companyId = app('currentCompany')->id ?? null;
        $accountId = $this->route('accountId');

        return [
            'code' => [
                'sometimes', 'string', 'max:20',
                Rule::unique('accounts', 'code')->where('company_id', $companyId)->ignore($accountId),
            ],
            'name_en' => ['sometimes', 'string', 'max:255'],
            'name_ne' => ['nullable', 'string', 'max:255'],
            'subtype' => ['nullable', 'string'],
            'parent_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'description' => ['nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
