<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FixedAsset extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id', 'category_id', 'code', 'name',
        'acquisition_date', 'acquisition_cost', 'salvage_value',
        'useful_life_months', 'method', 'in_service_date',
        'current_book_value', 'accumulated_depreciation',
        'disposed_at', 'disposal_proceeds', 'disposal_journal_entry_id',
        'created_by',
    ];

    protected $casts = [
        'acquisition_date' => 'date',
        'in_service_date' => 'date',
        'acquisition_cost' => 'decimal:4',
        'salvage_value' => 'decimal:4',
        'current_book_value' => 'decimal:4',
        'accumulated_depreciation' => 'decimal:4',
        'disposed_at' => 'datetime',
        'disposal_proceeds' => 'decimal:4',
    ];

    public function category()
    {
        return $this->belongsTo(FixedAssetCategory::class, 'category_id');
    }

    public function schedules()
    {
        return $this->hasMany(DepreciationSchedule::class, 'asset_id')->orderBy('scheduled_date');
    }
}
