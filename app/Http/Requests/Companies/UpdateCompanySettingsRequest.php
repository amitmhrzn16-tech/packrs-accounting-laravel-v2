<?php

namespace App\Http\Requests\Companies;

use App\Services\Accounting\ChartOfAccountsTemplates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCompanySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return true;
        }
        $companyId = $this->route('id') ?? $this->route('companyId');

        return $companyId && method_exists($user, 'hasCompanyAccess')
            && $user->hasCompanyAccess((string) $companyId);
    }

    public function rules(): array
    {
        $companyId = $this->route('id') ?? $this->route('companyId');

        // The advance cap is the control that forces an admin to sign off on a
        // large advance, so an accountant must not be able to raise it or turn
        // it off from the settings screen they can otherwise save.
        $capRules = $this->userCanSetAdvanceLimit((string) $companyId)
            ? ['sometimes']
            : ['prohibited'];

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            // Editable after creation: a company that started on the wrong
            // template shouldn't be stuck with the wrong dashboard. Changing it
            // only affects which sections render — the chart of accounts that
            // was already seeded is deliberately left alone.
            'profile' => ['sometimes', Rule::in(ChartOfAccountsTemplates::TEMPLATES)],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pan' => ['sometimes', 'nullable', 'string', 'max:50', Rule::unique('companies', 'pan')->ignore($companyId)],
            'pan_vat' => ['sometimes', 'nullable', 'string', 'max:50'],
            'vat_number' => ['sometimes', 'nullable', 'string', 'max:50', Rule::unique('companies', 'vat_number')->ignore($companyId)],
            'is_vat_registered' => ['sometimes', 'boolean'],
            'base_currency_id' => ['sometimes', 'integer', 'exists:currencies,id'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'fiscal_year_start' => ['sometimes', 'nullable', 'string', 'max:10'],
            'fiscal_year_start_month' => ['sometimes', 'integer', 'between:1,12'],
            'date_preference' => ['sometimes', Rule::in(['ad', 'bs', 'both'])],
            'locale' => ['sometimes', Rule::in(['en', 'ne'])],
            'rounding_policy' => ['sometimes', Rule::in(['round_half_up', 'bankers'])],
            'opening_balance' => ['sometimes', 'nullable', 'numeric'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address' => ['sometimes', 'nullable', 'string'],
            'logo_url' => ['sometimes', 'nullable', 'url'],
            'is_archived' => ['sometimes', 'boolean'],
            'slack_webhook_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'slack_modules' => ['sometimes', 'nullable', 'array'],
            'slack_modules.*' => ['boolean'],
            'notification_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'vendor_label' => ['sometimes', 'nullable', 'string', 'max:50'],
            'payroll_default_deductions' => ['sometimes', 'nullable', 'array'],
            'payroll_default_deductions.*.label' => ['required_with:payroll_default_deductions', 'string', 'max:100'],
            'payroll_default_deductions.*.amount' => ['required_with:payroll_default_deductions', 'numeric', 'min:0'],
            'payroll_default_bonuses' => ['sometimes', 'nullable', 'array'],
            'payroll_default_bonuses.*.label' => ['required_with:payroll_default_bonuses', 'string', 'max:100'],
            'payroll_default_bonuses.*.amount' => ['required_with:payroll_default_bonuses', 'numeric', 'min:0'],
            'rider_parcel_rate' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'advance_limit_enabled' => [...$capRules, 'boolean'],
            'advance_limit_amount' => [...$capRules, 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
        ];
    }

    public function messages(): array
    {
        return [
            'advance_limit_enabled.prohibited' => 'Only a company admin can change the advance limit.',
            'advance_limit_amount.prohibited' => 'Only a company admin can change the advance limit.',
        ];
    }

    private function userCanSetAdvanceLimit(string $companyId): bool
    {
        $user = $this->user();

        return $user
            && method_exists($user, 'canApproveAdvances')
            && $user->canApproveAdvances($companyId !== '' ? $companyId : null);
    }
}
