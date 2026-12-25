<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DailyCollection extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'daily_collections';

    protected $fillable = [
        'company_id', 'staff_id', 'date',
        'total_parcels', 'parcel_amount',
        'delivery_count', 'return_count',
        'cash_in', 'fonepay_in', 'return_amount',
        'notes', 'status',
        'review_comment', 'reviewed_by', 'reviewed_at',
        'daily_cash_payment_id',
        'dms_amount', 'mismatch_reason',
    ];

    protected $casts = [
        'date' => 'date',
        'parcel_amount' => 'decimal:2',
        'cash_in' => 'decimal:2',
        'fonepay_in' => 'decimal:2',
        'return_amount' => 'decimal:2',
        'dms_amount' => 'decimal:2',
        'reviewed_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    public function dailyCashPayment()
    {
        return $this->belongsTo(DailyCashPayment::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Sent although it did not match the DMS, and still does not. */
    public function needsAdmin(): bool
    {
        return $this->mismatch_reason !== null
            && ($this->dms_amount === null || abs($this->totalIn() - (float) $this->dms_amount) >= 0.01);
    }

    public function totalIn(): float
    {
        return (float) $this->cash_in + (float) $this->fonepay_in;
    }
}
