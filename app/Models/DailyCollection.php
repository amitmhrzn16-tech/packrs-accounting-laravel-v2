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
        'collection_lines',
        'notes', 'status',
        'review_comment', 'reviewed_by', 'reviewed_at',
        'daily_cash_payment_id',
    ];

    protected $casts = [
        'date' => 'date',
        'parcel_amount' => 'decimal:2',
        'cash_in' => 'decimal:2',
        'fonepay_in' => 'decimal:2',
        'return_amount' => 'decimal:2',
        'collection_lines' => 'array',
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

    public function totalIn(): float
    {
        $lines = $this->collection_lines;
        if (is_array($lines) && ! empty($lines)) {
            return (float) array_sum(array_map(fn ($l) => (float) ($l['amount'] ?? 0), $lines));
        }
        return (float) $this->cash_in + (float) $this->fonepay_in;
    }
}
