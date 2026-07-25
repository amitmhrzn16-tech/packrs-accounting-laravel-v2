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
    ];

    /** Accounting modules first, then the sidebar features. */
    public const OPTIONAL_MODULES = [
        ...self::ACCOUNTING_MODULES,
        ...self::FEATURE_MODULES,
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
