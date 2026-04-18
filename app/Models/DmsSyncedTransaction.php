<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DmsSyncedTransaction extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'sync_log_id',
        'company_id',
        'dms_type',
        'dms_date',
        'dms_account',
        'dms_category',
        'dms_particulars',
        'dms_amount',
        'dms_branch',
        'match_status',
        'transaction_id',
        'created_at',
    ];

    protected $casts = [
        'dms_date' => 'date',
        'dms_amount' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function dmsSyncLog(): BelongsTo
    {
        return $this->belongsTo(DmsSyncLog::class, 'sync_log_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }
}
