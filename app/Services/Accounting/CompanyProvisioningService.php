<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyModule;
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

    public function provision(
        Company $company,
        string $templateKey,
        array $enabledModules,
        ?User $by = null,
    ): void {
        DB::transaction(function () use ($company, $templateKey, $enabledModules, $by) {
            $this->applyChartOfAccounts($company, $templateKey);
            $this->applyModules($company, $enabledModules, $by);
            $this->roles->provisionForCompany($company);
            $this->taxes->provisionDefaults($company);
            $year = $this->periods->ensureYearForDate($company, now());
            $this->periods->createPeriodsForYear($year);
        });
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
            $candidate = substr($code, 0, $i) . str_repeat('0', $len - $i);
            if (isset($byCode[$candidate])) {
                return $byCode[$candidate];
            }
        }
        return null;
    }

    public function applyModules(Company $company, array $enabledModules, ?User $by): void
    {
        foreach (CompanyModule::OPTIONAL_MODULES as $key) {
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
