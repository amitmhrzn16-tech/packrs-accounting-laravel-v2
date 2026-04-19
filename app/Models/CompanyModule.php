<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class CompanyModule extends Model
{
    use BelongsToCompany;

    public const CORE_MODULES = ['gl', 'fin_stmt', 'multi_currency', 'tax'];

    public const OPTIONAL_MODULES = [
        'ar',
        'ap',
        'inventory',
        'banking',
        'payroll',
        'fixed_assets',
        'rbac',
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
