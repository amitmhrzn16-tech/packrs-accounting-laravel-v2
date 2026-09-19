<?php

namespace App\Http\Requests\Companies;

use App\Rules\CallableUrl;
use App\Services\Accounting\ChartOfAccountsTemplates;
use App\Support\CompanyFeature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCompanySettingsRequest extends FormRequest
{
    /**
     * Settings are an admin's to change, not every member's.
     *
     * This route sits outside the `companies/{companyId}` group, so the
     * `role.cap` middleware that stops a viewer writing anywhere else never
     * runs here. Membership alone used to be enough, which meant a read-only
     * viewer could archive the company, repoint its Slack webhook at a
     * receiver of their choosing, or rewrite the payroll defaults. The cap has
     * to be applied by hand for the same reason it exists elsewhere.
     */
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
        if (! $companyId || ! method_exists($user, 'companyRole')) {
            return false;
        }

        $role = $user->companyRole((string) $companyId);

        return $role !== null
            && in_array('edit', CompanyFeature::actionsForRole($role), true);
    }

    public function rules(): array
    {
        $companyId = $this->route('id') ?? $this->route('companyId');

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
            // Where approval notifications go. Whoever sets this reads every
            // approval the company raises, so it is checked twice: a caller
            // who cannot administer the company may not touch it at all, and
            // the URL itself may not point back inside our own network.
            'slack_webhook_url' => ['sometimes', 'nullable', 'url', 'max:500', new CallableUrl],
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
        ];
    }

    /**
     * The Slack fields are integration credentials, not preferences: the
     * webhook URL is the address every approval notice is copied to. Editing
     * the rest of the settings is an accountant's job; editing where the
     * company's notifications are delivered is not.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $touchesSlack = $this->has('slack_webhook_url') || $this->has('slack_modules');

            if ($touchesSlack && ! $this->userAdministersCompany()) {
                $validator->errors()->add(
                    'slack_webhook_url',
                    'Only a company admin can change the Slack integration.'
                );
            }
        });
    }

    private function userAdministersCompany(): bool
    {
        $user = $this->user();

        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return true;
        }

        $companyId = $this->route('id') ?? $this->route('companyId');

        return $companyId
            && method_exists($user, 'companyRole')
            && $user->companyRole((string) $companyId) === 'company_admin';
    }
}
