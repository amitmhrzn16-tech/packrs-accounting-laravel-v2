<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DmsSyncLog extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'config_id',
        'sync_type',
        'status',
        'sync_date',
        'income_count',
        'expense_count',
        'matched_count',
        'new_count',
        'package_count',
        'vendor_count',
        'posted_count',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'sync_date' => 'date',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function dmsSyncConfig(): BelongsTo
    {
        return $this->belongsTo(DmsSyncConfig::class, 'config_id');
    }

    public function dmsSyncedTransactions(): HasMany
    {
        return $this->hasMany(DmsSyncedTransaction::class, 'sync_log_id');
    }

    public function dmsPackages(): HasMany
    {
        return $this->hasMany(DmsPackage::class, 'sync_log_id');
    }
}
