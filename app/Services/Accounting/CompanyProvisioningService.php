<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyRole;
use App\Models\User;
use App\Services\RoleProvisionService;
use Illuminate\Support\Facades\DB;

/**
 * Applied on every company creation and on-demand to re-provision (idempotent).
 * Creates: CoA from template, default modules, default roles, default fiscal year.
 */
class CompanyProvisioningService
{
    public function __construct(
        private readonly RoleProvisionService $roles,
        private readonly FiscalPeriodService $periods,
        private readonly TaxRateProvisioner $taxes,
    ) {}

    public const DEFAULT_ENABLED_MODULES = ['banking', 'payroll'];

    /**
     * Default income/expense categories seeded for a personal / household
     * company so the income & expense entry forms are usable immediately.
     * These drive the day-to-day breakdown; the GL rolls them into the broad
     * accounts from ChartOfAccountsTemplates::personalTemplate().
     */
    public const DEFAULT_PERSONAL_CATEGORIES = [
        'income' => [
            'Salary & Wages',
            'Business & Freelance',
            'Investment & Interest',
            'Rental Income',
            'Gifts Received',
            'Other Income',
        ],
        'expense' => [
            'Food & Dining',
            'Groceries',
            'Housing & Rent',
            'Electricity & Water',
            'Internet & Mobile',
            'Fuel & Vehicle',
            'Public Transport',
            'Health & Medical',
            'Insurance',
            'Education',
            'Entertainment',
            'Shopping & Personal Care',
            'Subscriptions',
            'Travel',
            'Miscellaneous',
        ],
    ];

    /**
     * Modules enabled by default for a given CoA template when the caller does
     * not specify an explicit module set. A personal company only needs
     * banking (for reconciliation); income, expense, transactions and contra
     * entries all run on the core GL, and payroll is irrelevant.
     *
     * Only accounting modules are listed. Sidebar features (vendors, hr, …)
     * are opt-out — see Company::hasModule() — so they're on for every new
     * company without being named here.
     */
    public static function defaultModulesForTemplate(string $templateKey): array
    {
        return match ($templateKey) {
            'personal' => ['banking'],
            default => self::DEFAULT_ENABLED_MODULES,
        };
    }

    public function provision(
        Company $company,
        string $templateKey,
        array $enabledModules,
        ?User $by = null,
    ): void {
        DB::transaction(function () use ($company, $templateKey, $enabledModules, $by) {
            // Remember what kind of business this is. The template already
            // encodes it, and the dashboard needs to ask later — before this,
            // the key was used to seed accounts and then discarded.
            $company->forceFill(['profile' => $templateKey])->save();

            $this->applyChartOfAccounts($company, $templateKey);
            $this->applyModules($company, $enabledModules, $by);
            $this->applyDefaultCategories($company, $templateKey);
            // The permission roles (Spatie) and the roles a user is assigned
            // when added to a company are two different tables. Only the first
            // was provisioned, so every company created after the 2026-04
            // seed migrations had an empty role list — and an empty role list
            // means nobody can be added to that company at all.
            CompanyRole::provisionSystemRoles($company->id);
            $this->roles->provisionForCompany($company);
            $this->taxes->provisionDefaults($company);
            $year = $this->periods->ensureYearForDate($company, now());
            $this->periods->createPeriodsForYear($year);
        });
    }

    /**
     * Seed starter income/expense categories. Currently only the personal
     * template ships defaults; business templates keep the existing
     * add-your-own behaviour. Idempotent — re-provisioning won't duplicate.
     */
    public function applyDefaultCategories(Company $company, string $templateKey): void
    {
        if ($templateKey !== 'personal') {
            return;
        }

        foreach (self::DEFAULT_PERSONAL_CATEGORIES as $type => $names) {
            foreach ($names as $name) {
                $exists = Category::where('company_id', $company->id)
                    ->where('type', $type)
                    ->where('name', $name)
                    ->exists();

                if (! $exists) {
                    Category::create([
                        'company_id' => $company->id,
                        'name' => $name,
                        'type' => $type,
                    ]);
                }
            }
        }
    }

    public function applyChartOfAccounts(Company $company, string $templateKey): void
    {
        $template = ChartOfAccountsTemplates::get($templateKey);

        // Pass 1: create all accounts without parent linkage.
        $byCode = [];
        foreach ($template as $def) {
            $account = Account::withoutGlobalScope('company')
                ->where('company_id', $company->id)
                ->where('code', $def['code'])
                ->first();

            $attrs = [
                'company_id' => $company->id,
                'code' => $def['code'],
                'name_en' => $def['name_en'],
                'name_ne' => $def['name_ne'] ?? null,
                'type' => $def['type'],
                'subtype' => $def['subtype'] ?? null,
                'normal_balance' => in_array($def['type'], ['asset', 'expense'], true) ? 'debit' : 'credit',
                'is_system' => (bool) ($def['is_system'] ?? false),
                'is_control' => (bool) ($def['is_control'] ?? false),
                'control_type' => $def['control_type'] ?? null,
                'currency_id' => $company->base_currency_id,
                'is_active' => true,
            ];

            if ($account) {
                $account->fill($attrs)->save();
            } else {
                $account = Account::create($attrs);
            }

            $byCode[$def['code']] = $account;
        }

        // Pass 2: parent by zeroing trailing digits. For code `1110` the
        // candidates (in order) are `1100`, `1000`. The first existing one
        // becomes the parent. Top-level codes (like `1000`) get no parent.
        foreach ($byCode as $code => $account) {
            $parent = $this->findParentByCode((string) $code, $byCode);
            if ($parent && $account->parent_id !== $parent->id) {
                $account->parent_id = $parent->id;
                $account->save();
            }
        }
    }

    private function findParentByCode(string $code, array $byCode): ?Account
    {
        $len = strlen($code);
        for ($i = $len - 1; $i >= 0; $i--) {
            if ($code[$i] === '0') {
                continue;
            }
            $candidate = substr($code, 0, $i).str_repeat('0', $len - $i);
            if (isset($byCode[$candidate])) {
                return $byCode[$candidate];
            }
        }

        return null;
    }

    public function applyModules(Company $company, array $enabledModules, ?User $by): void
    {
        // Accounting modules are opt-in, so an explicit row is written either
        // way — absent means "not subscribed".
        foreach (CompanyModule::ACCOUNTING_MODULES as $key) {
            $enabled = in_array($key, $enabledModules, true);
            CompanyModule::updateOrCreate(
                ['company_id' => $company->id, 'module_key' => $key],
                [
                    'enabled' => $enabled,
                    'enabled_at' => $enabled ? now() : null,
                    'enabled_by' => $enabled ? $by?->id : null,
                ],
            );
        }

        // Sidebar features and admin entries are opt-out: leaving a key unlisted
        // must NOT write a disabled row, or every new company would provision
        // with an empty sidebar. Only write rows for ones explicitly named.
        foreach (CompanyModule::OPT_OUT_MODULES as $key) {
            if (! in_array($key, $enabledModules, true)) {
                continue;
            }
            CompanyModule::updateOrCreate(
                ['company_id' => $company->id, 'module_key' => $key],
                ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $by?->id],
            );
        }

        // Core modules (gl, fin_stmt, multi_currency, tax) stamped for audit.
        foreach (CompanyModule::CORE_MODULES as $key) {
            CompanyModule::updateOrCreate(
                ['company_id' => $company->id, 'module_key' => $key],
                [
                    'enabled' => true,
                    'enabled_at' => now(),
                    'enabled_by' => $by?->id,
                ],
            );
        }
    }
}
