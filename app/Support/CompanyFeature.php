<?php

namespace App\Support;

/**
 * Canonical list of permission-gated sidebar features. These keys drive both
 * the Permissions UI and the sidebar's visibility filter on the frontend.
 * Must stay in sync with frontend/src/lib/company-features.ts.
 */
class CompanyFeature
{
    /** Always available — never hidden, never gated. */
    public const ALWAYS_ON = ['dashboard', 'settings'];

    /** Features that super_admin grants per-user. */
    public const GRANTABLE = [
        'income',
        'expenses',
        'transactions',
        'payables',
        'staff',
        'hr',
        'attendance',
        'salary',
        'advances',
        'daily_cash',
        'vendors',
        'cod_cashout',
        'intercompany',
        'contra',
        'bank_recon',
        'reconciliation',
        'cash_reconciliation',
        'reports',
        'dms_sync',
        'ncm',
        'integrations',
        'fixed_assets',
        'inventory',
        'exchange_orders',
        'expense_vouchers',
        'documents',
        // The double-entry books. Built long ago and never given a front door:
        // every endpoint existed and no screen called one.
        'general_ledger',
        // Previously role-only. They stay auto-granted to company_admin in
        // /my-features, so making them grantable adds a way to give them to
        // somebody else without taking them from anyone.
        'complaints',
        'audit_log',
        'deleted_entries',
    ];

    public const LABELS = [
        'dashboard' => 'Dashboard',
        'income' => 'Income',
        'expenses' => 'Expenses',
        'transactions' => 'Transactions',
        'payables' => 'Payables',
        'staff' => 'Staff & Riders',
        'hr' => 'HR Dashboard',
        'attendance' => 'Attendance & Leaves',
        'salary' => 'Salary Payments',
        'advances' => 'Advances',
        'daily_cash' => 'Daily Cash',
        'vendors' => 'Vendors / Clients',
        'cod_cashout' => 'COD Cashout',
        'intercompany' => 'Intercompany',
        'contra' => 'Contra Entries',
        'bank_recon' => 'Bank Reconciliation',
        'reconciliation' => 'Legacy Reconciliation',
        'cash_reconciliation' => 'Cash Reconciliation',
        'reports' => 'Reports',
        'dms_sync' => 'DMS Sync',
        'ncm' => 'NCM (Nepal Can Move)',
        'integrations' => 'Integrations',
        'fixed_assets' => 'Assets',
        'inventory' => 'Inventory',
        'exchange_orders' => 'Exchange Orders',
        'expense_vouchers' => 'Expense Vouchers',
        'documents' => 'Documents',
        'general_ledger' => 'General Ledger',
        'complaints' => 'Complaints',
        'audit_log' => 'Audit Log',
        'deleted_entries' => 'Deleted Entries',
        'settings' => 'Settings',
    ];

    public const ACTIONS = ['view', 'add', 'edit', 'delete', 'approve', 'comments'];

    /**
     * Actions that exist on one module only.
     *
     * `verify` is the middle link of the expense-voucher chain: somebody checks
     * the claim is real before anybody releases money for it. It is deliberately
     * not in ACTIONS — a universal action would put a Verify checkbox against
     * all twenty-eight modules, twenty-seven of which have nothing to verify,
     * and a permission screen that offers meaningless choices teaches people to
     * stop reading it.
     */
    public const MODULE_EXTRA_ACTIONS = [
        'expense_vouchers' => ['verify'],
    ];

    /** Every action that means something on a given module. */
    public static function actionsFor(string $module): array
    {
        return array_merge(self::ACTIONS, self::MODULE_EXTRA_ACTIONS[$module] ?? []);
    }

    /** What a role may hold on a given module — the two caps, intersected. */
    public static function actionsForRoleOnModule(string $role, string $module): array
    {
        return array_values(array_intersect(
            self::actionsFor($module),
            self::actionsForRole($role),
        ));
    }

    /**
     * Modules whose screens need staff NAMES — a filter, a column, the picker
     * on a form — without needing the Staff module itself.
     *
     * Each of these pages used to fetch the full staff list, so anybody granted
     * (say) Advances but not Staff got a 403 on that second request and the
     * page rendered blank: the module they had been granted was unusable
     * because of one they had not. They read StaffController::options instead,
     * which serves names and nothing else to holders of any module below.
     *
     * Payroll figures are not names: options only adds salary and join date
     * for a caller who holds the `salary` module, which is the grant that
     * already means "may see what people are paid".
     */
    public const STAFF_PICKER_MODULES = [
        'staff',
        'advances',
        'salary',
        'daily_cash',
        'attendance',
        'hr',
        'expense_vouchers',
        'income',
        'expenses',
        'transactions',
        'cod_cashout',
        'complaints',
        'reports',
    ];

    /**
     * Maximum action set a role may be granted, regardless of the payload sent
     * by the client. Used by CompanyUserController to clamp grants on store /
     * update so a "viewer" can never end up with edit/delete/approve, even if
     * the UI is buggy or the request is hand-crafted.
     *
     * Custom (non-system) roles fall back to ACTIONS — they are configured by
     * super admins, so we don't gate them here.
     */
    public const ROLE_ACTIONS = [
        'company_admin' => ['view', 'add', 'edit', 'delete', 'approve', 'comments', 'verify'],
        // An accountant checks the claim and cannot release the money for it,
        // which is the separation the chain exists to create.
        'accountant' => ['view', 'add', 'edit', 'comments', 'verify'],
        'hr_manager' => ['view', 'add', 'edit', 'approve', 'comments', 'verify'],
        'viewer' => ['view'],
    ];

    /**
     * Module bundles seeded by default for system roles. Used by the API to
     * pre-fill HR-related grants when an HR Manager is assigned to a company.
     */
    public const ROLE_DEFAULT_MODULES = [
        'hr_manager' => ['staff', 'hr', 'attendance', 'salary', 'advances', 'daily_cash', 'reports'],
    ];

    public static function all(): array
    {
        return array_values(array_unique(array_merge(self::ALWAYS_ON, self::GRANTABLE)));
    }

    /**
     * Returns the allowed actions for a role key. Unknown roles (custom roles
     * created by a super admin) get the full action set.
     */
    public static function actionsForRole(string $role): array
    {
        return self::ROLE_ACTIONS[$role] ?? self::ACTIONS;
    }
}
