<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Account extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id',
        'code',
        'name_en',
        'name_ne',
        'type',
        'subtype',
        'normal_balance',
        'parent_id',
        'currency_id',
        'is_active',
        'is_system',
        'is_control',
        'control_type',
        'description',
        'opening_balance',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_system' => 'boolean',
        'is_control' => 'boolean',
        'opening_balance' => 'decimal:4',
    ];

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
