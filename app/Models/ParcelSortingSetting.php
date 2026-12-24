<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's switches for sorting parcels. Everything starts off. */
class ParcelSortingSetting extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'enabled', 'max_per_rider',
        'slack_enabled', 'slack_channel_id', 'slack_at', 'slack_posted_on',
        'run_requested_at', 'last_run_at', 'last_run_note', 'count_year', 'count_note',
        'dispatch_mode', 'dispatch_sure', 'dispatch_daily_limit', 'ncm_mode', 'ncm_daily_limit', 'ncm_note',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'count_year' => 'boolean',
        'dispatch_sure' => 'float',
        'dispatch_daily_limit' => 'integer',
        'ncm_daily_limit' => 'integer',
        'max_per_rider' => 'integer',
        'slack_enabled' => 'boolean',
        'slack_posted_on' => 'date:Y-m-d',
        'run_requested_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

    protected $attributes = [
        'enabled' => false, 'max_per_rider' => 30, 'slack_enabled' => false, 'slack_at' => '13:30', 'count_year' => false,
        'dispatch_mode' => 'off', 'dispatch_sure' => 0.95, 'dispatch_daily_limit' => 20,
        'ncm_mode' => 'off', 'ncm_daily_limit' => 20,
    ];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
