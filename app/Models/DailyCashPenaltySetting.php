<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DailyCashPenaltySetting extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'enabled',
        'timeframe',
        'tier1_count', 'tier1_amount',
        'tier2_count', 'tier2_amount',
        'tier3_amount',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'tier1_count' => 'integer',
        'tier2_count' => 'integer',
        'tier1_amount' => 'decimal:2',
        'tier2_amount' => 'decimal:2',
        'tier3_amount' => 'decimal:2',
    ];

    public static function defaultsForCompany(string $companyId): array
    {
        return [
            'company_id' => $companyId,
            'enabled' => true,
            'timeframe' => 'monthly',
            'tier1_count' => 3,
            'tier1_amount' => 100,
            'tier2_count' => 2,
            'tier2_amount' => 200,
            'tier3_amount' => 500,
        ];
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
