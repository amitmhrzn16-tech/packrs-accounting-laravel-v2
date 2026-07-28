<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NcmSyncLog extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'config_id',
        'sync_type',
        'status',
        'from_date',
        'to_date',
        'fetched_count',
        'created_count',
        'updated_count',
        'matched_count',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'from_date' => 'date',
        'to_date' => 'date',
        'fetched_count' => 'integer',
        'created_count' => 'integer',
        'updated_count' => 'integer',
        'matched_count' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function config(): BelongsTo
    {
        return $this->belongsTo(NcmConfig::class, 'config_id');
    }
}
