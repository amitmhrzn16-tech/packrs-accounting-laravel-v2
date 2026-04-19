<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FixedAssetCategory extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id', 'name', 'default_useful_life_months', 'default_method',
        'asset_account_id', 'accumulated_depreciation_account_id', 'depreciation_expense_account_id',
    ];

    public function assets()
    {
        return $this->hasMany(FixedAsset::class, 'category_id');
    }
}
