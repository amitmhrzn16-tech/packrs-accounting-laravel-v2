<?php

namespace App\Support;

use App\Models\CompanyModule;

/**
 * What a company's dashboard should show, given the kind of business it is.
 *
 * The profile is the chart-of-accounts template chosen at company creation —
 * the same key that seeded the accounts, so the dashboard and the books agree
 * on what the business does.
 *
 * A section appears only when the profile asks for it AND the module behind it
 * is enabled. Both gates matter: a retail company with inventory switched off
 * shouldn't see a stock panel, and a courier shouldn't see one at all.
 *
 * Order is meaningful — it is the order the sections render in, so the figure a
 * given business cares about most sits at the top.
 */
class CompanyProfile
{
    /** Section keys the dashboard knows how to render. */
    public const SECTIONS = [
        'cash_summary',      // income / expense / net, by payment method
        'profit_loss',       // revenue vs expenses from the chart of accounts
        'balance_sheet',     // assets / liabilities / equity
        'receivables',       // AR ageing and open invoices
        'payables',          // AP and open bills
        'cod_flow',          // COD collected vs cashed out
        'dms_packages',      // package + vendor COD from the DMS sync
        'riders',            // rider collections and reconciliation
        'daily_cash',        // cash float submissions
        'payroll',           // salary run for the month
        'advances',          // staff advances outstanding
        'inventory',         // stock value and movement
        'top_items',         // best-selling items
        'top_customers',     // revenue by customer
        'expense_categories', // spend split by category
        'cash_forecast',     // forecast cash position
        'recent_activity',   // latest transactions
    ];

    /**
     * Which module each section needs. Sections with no entry are always
     * available — they read core data every company has.
     */
    private const SECTION_MODULE = [
        'receivables' => 'ar',
        'payables' => 'ap',
        'cod_flow' => 'cod_cashout',
        'dms_packages' => 'dms_sync',
        'riders' => 'staff',
        'daily_cash' => 'daily_cash',
        'payroll' => 'salary',
        'advances' => 'advances',
        'inventory' => 'inventory',
        'top_items' => 'inventory',
        'top_customers' => 'ar',
        'expense_categories' => 'expenses',
        'recent_activity' => 'transactions',
    ];

    /**
     * Sections per profile, in render order.
     *
     * `logistics` is deliberately the existing courier dashboard, unchanged and
     * in its current order — it is the one view running in production and there
     * is nothing to gain from rearranging it.
     */
    private const PROFILE_SECTIONS = [
        'logistics' => [
            'cash_summary', 'cod_flow', 'dms_packages', 'riders', 'daily_cash',
            'payroll', 'advances', 'expense_categories', 'cash_forecast', 'recent_activity',
        ],
        'retail' => [
            'profit_loss', 'cash_summary', 'inventory', 'top_items',
            'receivables', 'payables', 'balance_sheet', 'expense_categories',
            'cash_forecast', 'recent_activity',
        ],
        'clothing' => [
            'profit_loss', 'cash_summary', 'inventory', 'top_items',
            'receivables', 'payables', 'balance_sheet', 'expense_categories',
            'cash_forecast', 'recent_activity',
        ],
        'manufacturing' => [
            'profit_loss', 'inventory', 'top_items', 'payables', 'receivables',
            'cash_summary', 'balance_sheet', 'payroll', 'advances', 'expense_categories',
            'cash_forecast', 'recent_activity',
        ],
        'service' => [
            'profit_loss', 'receivables', 'top_customers', 'cash_summary',
            'payables', 'balance_sheet', 'payroll', 'advances', 'expense_categories',
            'cash_forecast', 'recent_activity',
        ],
        // A personal ledger has no customers, stock or staff — spending
        // against income is the whole story.
        'personal' => [
            'cash_summary', 'expense_categories', 'profit_loss',
            'cash_forecast', 'recent_activity',
        ],
        'blank' => [
            'cash_summary', 'profit_loss', 'balance_sheet', 'receivables',
            'payables', 'expense_categories', 'cash_forecast', 'recent_activity',
        ],
    ];

    /** Human labels, for the profile picker in company settings. */
    public const LABELS = [
        'logistics' => 'Courier / Logistics',
        'retail' => 'Retail',
        'clothing' => 'Clothing',
        'manufacturing' => 'Manufacturing',
        'service' => 'Service business',
        'personal' => 'Personal finances',
        'blank' => 'General',
    ];

    /** Falls back to the generic layout for a profile we don't recognise. */
    public static function sectionsFor(string $profile): array
    {
        return self::PROFILE_SECTIONS[$profile] ?? self::PROFILE_SECTIONS['blank'];
    }

    /**
     * Sections this company should actually render: what the profile asks for,
     * less anything whose module is switched off.
     *
     * @param  array<string,bool>  $moduleState  module key => enabled
     */
    public static function resolve(string $profile, array $moduleState): array
    {
        return array_values(array_filter(
            self::sectionsFor($profile),
            function (string $section) use ($moduleState) {
                $module = self::SECTION_MODULE[$section] ?? null;

                return $module === null || ($moduleState[$module] ?? true);
            },
        ));
    }

    /**
     * Whether this profile keeps the courier behaviour.
     *
     * Used to leave the logistics dashboard exactly as it is rather than
     * routing it through the accounting-first layout.
     */
    public static function isCourier(string $profile): bool
    {
        return $profile === 'logistics';
    }

    /**
     * Module enablement as a flat map, honouring the opt-out convention: a
     * feature module is on unless a row explicitly disables it, while an
     * accounting module is off unless a row enables it.
     */
    public static function moduleState(string $companyId): array
    {
        // withoutCompanyScope: CompanyModule is scoped to the request's current
        // company, so asking about any OTHER company — a vendor portal being
        // provisioned, say — would match nothing and silently report every
        // module at its default instead of what the company actually has.
        $rows = CompanyModule::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->pluck('enabled', 'module_key')
            ->map(fn ($v) => (bool) $v)
            ->all();

        $state = [];
        foreach (CompanyModule::allKeys() as $key) {
            $state[$key] = $rows[$key]
                ?? in_array($key, CompanyModule::OPT_OUT_MODULES, true);
        }

        return $state;
    }
}
