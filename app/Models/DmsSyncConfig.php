<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DmsSyncConfig extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'dms_base_url',
        'dms_username',
        'dms_password',
        'branch_id',
        'branch_name',
        'sync_enabled',
        'sync_frequency',
        'last_sync_at',
    ];

    protected $casts = [
        'sync_enabled' => 'boolean',
        'last_sync_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function dmsSyncLogs(): HasMany
    {
        return $this->hasMany(DmsSyncLog::class, 'config_id');
    }
}
