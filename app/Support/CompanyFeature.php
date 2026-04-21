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
        'staff',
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
    ];

    public const LABELS = [
        'dashboard' => 'Dashboard',
        'income' => 'Income',
        'expenses' => 'Expenses',
        'transactions' => 'Transactions',
        'staff' => 'Staff & Riders',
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
        'settings' => 'Settings',
    ];

    public const ACTIONS = ['view', 'add', 'edit', 'delete', 'approve', 'comments'];

    public static function all(): array
    {
        return array_values(array_unique(array_merge(self::ALWAYS_ON, self::GRANTABLE)));
    }
}
