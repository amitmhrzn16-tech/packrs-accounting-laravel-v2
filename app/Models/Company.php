<?php

namespace App\Models;

use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Company extends Model
{
    use HasFactory, HasUuids, LogsAuditActivity, SoftDeletes;

    /**
     * The outstanding-advance cap a company gets before anyone edits it, and
     * the fallback when the column is null. Companies set their own figure —
     * or switch the control off — in Settings → Payroll & Cash.
     */
    public const DEFAULT_ADVANCE_LIMIT = 7000.0;

    protected $fillable = [
        'name',
        // Which kind of business this is — the chart-of-accounts template key.
        // Drives which dashboard sections render. See App\Support\CompanyProfile.
        'profile',
        'legal_name',
        'pan',
        'pan_vat',
        'vat_number',
        'is_vat_registered',
        'fiscal_year_start',
        'fiscal_year_start_month',
        'currency',
        'base_currency_id',
        'date_preference',
        'locale',
        'timezone',
        'rounding_policy',
        'opening_balance',
        'logo_url',
        'slack_webhook_url',
        'slack_modules',
        'slack_commands_enabled',
        'slack_actions_enabled',
        'is_archived',
        'email',
        'phone',
        'address',
        'created_by_id',
        'payroll_default_deductions',
        'payroll_default_bonuses',
        'notification_email',
        'rider_parcel_rate',
        'vendor_label',
        'advance_limit_enabled',
        'advance_limit_amount',
        'voucher_particulars',
        'office_lat',
        'office_lng',
        'office_radius_m',
        'attendance_grace_minutes',
        'late_action',
        'absence_fine_mode',
        'absence_fine_value',
        'overtime_mode',
        'overtime_all_on_off_days',
        'overtime_daily_hours',
        'overtime_min_minutes',
        'overtime_round_minutes',
        'overtime_max_minutes',
        'default_check_in_time',
        'default_check_out_time',
        'weekly_off_days',
        'clear_inactive_staff_attendance',
    ];

    /** The Slack signing secret never leaves the server. */
    protected $hidden = ['slack_signing_secret'];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'rider_parcel_rate' => 'decimal:2',
        'is_archived' => 'boolean',
        'is_vat_registered' => 'boolean',
        'fiscal_year_start_month' => 'integer',
        'payroll_default_deductions' => 'array',
        'payroll_default_bonuses' => 'array',
        'slack_modules' => 'array',
        'slack_commands_enabled' => 'boolean',
        'slack_actions_enabled' => 'boolean',
        // Not fillable on purpose: saved only by SlackController::saveSigningSecret,
        // and never written to the activity log, which logs fillable columns.
        'slack_signing_secret' => \App\Casts\EncryptedLegacyString::class,
        'advance_limit_enabled' => 'boolean',
        'clear_inactive_staff_attendance' => 'boolean',
        'advance_limit_amount' => 'decimal:2',
        'voucher_particulars' => 'array',
        'office_lat' => 'decimal:7',
        'office_lng' => 'decimal:7',
        'office_radius_m' => 'integer',
        'attendance_grace_minutes' => 'integer',
        'absence_fine_value' => 'decimal:2',
        'overtime_all_on_off_days' => 'boolean',
        'overtime_daily_hours' => 'decimal:2',
        'overtime_min_minutes' => 'integer',
        'overtime_round_minutes' => 'integer',
        'overtime_max_minutes' => 'integer',
        'weekly_off_days' => 'array',
    ];

    /**
     * The outstanding-advance cap this company enforces, or null when the
     * control is switched off. Callers check for null rather than comparing
     * against a sentinel figure — "no cap" is not "a very large cap".
     */
    public function advanceOutstandingCap(): ?float
    {
        if (! $this->advance_limit_enabled) {
            return null;
        }

        return $this->advance_limit_amount === null
            ? self::DEFAULT_ADVANCE_LIMIT
            : (float) $this->advance_limit_amount;
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'company_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function companyUsers()
    {
        return $this->hasMany(CompanyUser::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function categories()
    {
        return $this->hasMany(Category::class);
    }

    public function bankAccounts()
    {
        return $this->hasMany(BankAccount::class);
    }

    public function staff()
    {
        return $this->hasMany(Staff::class);
    }

    public function vendors()
    {
        return $this->hasMany(Vendor::class);
    }

    public function codCashouts()
    {
        return $this->hasMany(CodCashout::class);
    }

    public function baseCurrency()
    {
        return $this->belongsTo(Currency::class, 'base_currency_id');
    }

    public function accounts()
    {
        return $this->hasMany(Account::class);
    }

    public function fiscalYears()
    {
        return $this->hasMany(FiscalYear::class);
    }

    public function fiscalPeriods()
    {
        return $this->hasMany(FiscalPeriod::class);
    }

    public function journalEntries()
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function modules()
    {
        return $this->hasMany(CompanyModule::class);
    }

    /**
     * Two different defaults, deliberately:
     *
     *  - Accounting modules (ar, ap, banking, payroll, …) are opt-IN. A missing
     *    row means the company never subscribed, so the module is off.
     *  - Sidebar features and admin-only entries (vendors, hr, dms_sync,
     *    complaints, audit_log, …) are opt-OUT. They shipped switched on for
     *    everyone long before they became toggleable, so only an explicit
     *    `enabled = false` row turns one off. A missing row means on — which
     *    also keeps companies created outside the full provisioning path
     *    (imports, factories, older seeds) from losing their sidebar.
     */
    /**
     * Whether this company is somebody's vendor portal rather than a courier.
     *
     * Two independent signals, because they can each exist without the other: a
     * `vendors.portal_company_id` pointing here (how it was linked), and a DMS
     * config on `perspective = vendor` (how it keeps its books). A company
     * attached as a portal may never have had its config touched, and a company
     * set to the vendor perspective by hand is telling us the same thing.
     *
     * It decides which side of the trade this company is on, so it changes what
     * its P&L counts and what its sidebar offers — a vendor does not earn the
     * courier's charges, and does not create cashouts.
     */
    public function isVendorPortal(): bool
    {
        static $cache = [];

        return $cache[$this->id] ??= DB::table('vendors')
            ->where('portal_company_id', $this->id)
            ->exists()
            || DB::table('dms_sync_configs')
                ->where('company_id', $this->id)
                ->where('perspective', 'vendor')
                ->exists();
    }

    /**
     * Whether this company buys stock rather than delivering other people's.
     *
     * A vendor portal by definition, and the shop templates by choice: on those
     * books a "vendor" is a supplier they pay, so the useful figure against one
     * is what has been spent with them — not COD settled to them, which is the
     * courier's relationship and the only thing the statement used to show.
     */
    public function buysFromVendors(): bool
    {
        return $this->isVendorPortal()
            || in_array($this->profile, ['retail', 'clothing'], true);
    }

    /**
     * The company's own clock.
     *
     * `config('app.timezone')` is UTC and a company defaults to
     * Asia/Kathmandu, so for the first five and three quarter hours of each
     * Nepali day the server's date is still yesterday's. Anything that turns
     * "now" into a calendar day and compares it with a stored date — a
     * leaving date, an attendance date, an invoice's due date — gets the wrong
     * answer for that whole window, and the right one for the rest of the day,
     * which is why it goes unnoticed.
     *
     * So the question "what day is it here?" has one answer, and it lives on
     * the company that defines it. OfficeAttendanceRules asks this rather than
     * keeping its own copy.
     */
    public function timezoneName(): string
    {
        // `?:` rather than `??`: the column is NOT NULL with a default, so the
        // value to guard against is a blank one, not a missing one.
        return $this->timezone ?: config('app.timezone', 'UTC');
    }

    /** Now, on that clock. */
    public function now(): Carbon
    {
        return Carbon::now($this->timezoneName());
    }

    /**
     * Today on that clock, at midnight — the same shape as Carbon::today(),
     * so it drops into a date comparison where that used to be.
     */
    public function today(): Carbon
    {
        return $this->now()->startOfDay();
    }

    public function hasModule(string $key): bool
    {
        if (in_array($key, CompanyModule::CORE_MODULES, true)) {
            return true;
        }

        if (in_array($key, CompanyModule::OPT_OUT_MODULES, true)) {
            return ! $this->moduleRows()
                ->where('module_key', $key)
                ->where('enabled', false)
                ->exists();
        }

        return $this->moduleRows()
            ->where('module_key', $key)
            ->where('enabled', true)
            ->exists();
    }

    /**
     * This company's module rows, read without the ambient company scope.
     *
     * `modules()` inherits CompanyModule's global scope, which narrows to
     * whatever `currentCompany` is bound to. Asking company A about its modules
     * while B is current therefore matched nothing — and for an opt-out module,
     * "no disabling row" reads as ON. So a portal was reported to carry modules
     * it had explicitly switched off, and the vendor's login was granted them:
     * a Girliyapa portal user held `ncm` despite that portal disabling it.
     *
     * The relation is already keyed on company_id, so the scope only ever
     * removed correct rows.
     */
    private function moduleRows()
    {
        return $this->modules()->withoutGlobalScope('company');
    }

    /**
     * Every module key that's on for this company, resolved in PHP off the
     * loaded `modules` relation so a list of companies costs one query rather
     * than one per company per key.
     *
     * Exposed on the company list payload so the client can avoid firing
     * requests at module-gated endpoints that are guaranteed to 404.
     *
     * @return array<int, string>
     */
    public function enabledModuleKeys(): array
    {
        // Same reasoning as hasModule(): the ambient company scope would hide
        // this company's own rows whenever a different company is current.
        $rows = $this->relationLoaded('modules') ? $this->modules : $this->moduleRows()->get();
        $byKey = $rows->keyBy('module_key');

        return array_values(array_filter(
            CompanyModule::allKeys(),
            function (string $key) use ($byKey) {
                if (in_array($key, CompanyModule::CORE_MODULES, true)) {
                    return true;
                }
                $row = $byKey->get($key);

                // Mirrors hasModule(): opt-out keys are on unless explicitly
                // disabled, everything else is off until explicitly enabled.
                return in_array($key, CompanyModule::OPT_OUT_MODULES, true)
                    ? ! ($row && ! $row->enabled)
                    : (bool) ($row?->enabled);
            },
        ));
    }
}
