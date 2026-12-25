<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's switch for the nightly money check. Starts off. */
class MoneyCheckSetting extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'enabled', 'enabled_by', 'requested_at', 'last_tried_at', 'last_run_at', 'last_result', 'note',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'requested_at' => 'datetime',
        'last_tried_at' => 'datetime',
        'last_run_at' => 'datetime',
        'last_result' => 'array',
    ];

    protected $attributes = ['enabled' => false];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
