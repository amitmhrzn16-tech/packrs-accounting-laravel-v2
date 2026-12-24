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
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'count_year' => 'boolean',
        'max_per_rider' => 'integer',
        'slack_enabled' => 'boolean',
        'slack_posted_on' => 'date:Y-m-d',
        'run_requested_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

    protected $attributes = [
        'enabled' => false, 'max_per_rider' => 30, 'slack_enabled' => false, 'slack_at' => '13:30', 'count_year' => false,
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
