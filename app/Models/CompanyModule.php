<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class CompanyModule extends Model
{
    use BelongsToCompany;

    public const CORE_MODULES = ['gl', 'fin_stmt', 'multi_currency', 'tax'];

    /**
     * Accounting-domain modules. These gate whole route groups via the
     * `module:` middleware (see routes/api.php) and are not tied one-to-one
     * to anything in the sidebar.
     */
    public const ACCOUNTING_MODULES = [
        'ar',
        'ap',
        'inventory',
        'banking',
        'payroll',
        'fixed_assets',
        'rbac',
    ];

    /**
     * Sidebar features that can also be switched off for the whole company, on
     * top of the per-user grants. Mirrors CompanyFeature::GRANTABLE minus the
     * keys already covered by ACCOUNTING_MODULES (fixed_assets), so every
     * sidebar entry has exactly one company-level toggle.
     *
     * ALWAYS_ON features (dashboard, settings) are deliberately absent —
     * disabling Settings would hide the very tab used to re-enable things.
     *
     * Kept as a literal (not computed) because it feeds Rule::in() and other
     * constant expressions. CompanyModuleRegistryTest asserts it stays in sync
     * with CompanyFeature::GRANTABLE.
     */
    public const FEATURE_MODULES = [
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
        'exchange_orders',
        'expense_vouchers',
        'documents',
        // The double-entry books: journal, trial balance and per-account
        // ledger. Toggleable like the rest, so a company that keeps no formal
        // books is not shown three screens it will never open.
        'general_ledger',
        'ncm',
        'integrations',
    ];

    /**
     * Admin-only sidebar entries. These are gated by role rather than by a
     * per-user grant (they're deliberately not in CompanyFeature::GRANTABLE —
     * making them grantable would drop them for every company_admin who has no
     * explicit grant), but a company should still be able to switch them off.
     *
     * Opt-out like FEATURE_MODULES: on unless explicitly disabled.
     */
    public const ADMIN_MODULES = [
        'complaints',
        'audit_log',
        'deleted_entries',
    ];

    /** Accounting modules first, then sidebar features, then admin-only entries. */
    public const OPTIONAL_MODULES = [
        ...self::ACCOUNTING_MODULES,
        ...self::FEATURE_MODULES,
        ...self::ADMIN_MODULES,
    ];

    /** Every key that defaults to on unless a disabled row exists. */
    public const OPT_OUT_MODULES = [
        ...self::FEATURE_MODULES,
        ...self::ADMIN_MODULES,
    ];

    protected $fillable = [
        'company_id',
        'module_key',
        'enabled',
        'enabled_at',
        'enabled_by',
        'settings',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'enabled_at' => 'datetime',
        'settings' => 'array',
    ];

    public function enabledBy()
    {
        return $this->belongsTo(User::class, 'enabled_by');
    }

    public static function allKeys(): array
    {
        return array_merge(self::CORE_MODULES, self::OPTIONAL_MODULES);
    }
}
