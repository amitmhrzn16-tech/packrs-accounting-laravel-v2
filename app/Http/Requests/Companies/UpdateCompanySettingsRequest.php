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
        // large advance, so nobody who cannot give that sign-off may raise it
        // or turn it off from the settings screen they can otherwise save.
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
            'slack_commands_enabled' => ['sometimes', 'boolean'],
            'slack_actions_enabled' => ['sometimes', 'boolean'],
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
            // The particulars a rider picks from when asking for money. Each
            // may carry the expense category it books to, so a rider's "Fuel"
            // arrives already classified; the category is scoped to this
            // company, since an id from another tenant's chart would book the
            // expense into books nobody here can read.
            'voucher_particulars' => ['sometimes', 'nullable', 'array', 'max:100'],
            'voucher_particulars.*.label' => ['required_with:voucher_particulars', 'string', 'max:255'],
            'voucher_particulars.*.amount' => ['nullable', 'numeric', 'min:0'],
            'voucher_particulars.*.per_parcel' => ['nullable', 'numeric', 'min:0'],
            // Where the office is, when it opens, and how late is late. Left
            // null the whole scheme is off: nothing is geofenced and nobody is
            // late, which is how a company that has not filled these in keeps
            // working exactly as before.
            'office_lat' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'office_lng' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'office_radius_m' => ['sometimes', 'nullable', 'integer', 'between:20,20000'],
            'attendance_grace_minutes' => ['sometimes', 'nullable', 'integer', 'between:0,240'],
            // What being late (or leaving early) does: halve the day, or only
            // be written down.
            'late_action' => ['sometimes', Rule::in(['half_day', 'report_only'])],
            // A fine per day absent without approved leave: money, or days' pay.
            'absence_fine_mode' => ['sometimes', Rule::in(['off', 'amount', 'days'])],
            'absence_fine_value' => ['sometimes', 'numeric', 'min:0', 'max:99999',
                Rule::when($this->input('absence_fine_mode') === 'days', ['max:5'])],
            'overtime_mode' => ['sometimes', Rule::in(['off', 'after_shift', 'daily_hours'])],
            'overtime_all_on_off_days' => ['sometimes', 'boolean'],
            'overtime_daily_hours' => ['sometimes', 'numeric', 'between:1,24'],
            'overtime_min_minutes' => ['sometimes', 'integer', 'between:0,480'],
            'overtime_round_minutes' => ['sometimes', Rule::in([0, 15, 30, 60])],
            'overtime_max_minutes' => ['sometimes', 'nullable', 'integer', 'between:15,1440'],
            'default_check_in_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'default_check_out_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'weekly_off_days' => ['sometimes', 'nullable', 'array', 'max:7'],
            'weekly_off_days.*' => ['integer', 'between:1,7'],
            // Inactive staff and riders drop out of the attendance list and the
            // punch list, and attendance after their last working day is
            // cleared. See App\Services\Hr\InactiveStaffAttendance.
            'clear_inactive_staff_attendance' => ['sometimes', 'boolean'],
            // The clock the shift hours are read against. Validated against the
            // real zone list, since a typo here silently shifts everybody's
            // working day.
            'timezone' => ['sometimes', 'string', 'timezone'],
            'voucher_particulars.*.category_id' => [
                'nullable',
                'string',
                Rule::exists('categories', 'id')->where('company_id', $companyId),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'advance_limit_enabled.prohibited' => 'Only an admin who can approve advances may change the advance limit.',
            'advance_limit_amount.prohibited' => 'Only an admin who can approve advances may change the advance limit.',
        ];
    }

    /**
     * The same two tests approving an over-limit advance already passes: the
     * company_admin role, and the advances:approve grant the route middleware
     * (`feature:advances,approve`) checks. Whoever may raise the limit is
     * whoever could have approved past it anyway — and an admin who was never
     * granted approval on advances does not get the limit through a side door.
     */
    private function userCanSetAdvanceLimit(string $companyId): bool
    {
        $user = $this->user();
        if (! $user || $companyId === '') {
            return false;
        }

        return $user->canApproveAdvances($companyId)
            && $user->hasFeatureAccess($companyId, 'advances', 'approve');
    }
}
