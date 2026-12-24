<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A new parcel, the rider it was sorted to and why. */
class SortedParcel extends Model
{
    use HasUuids;

    /** What a rider or the office can write after calling the receiver. */
    public const CALL_RESULTS = ['will_receive', 'no_answer', 'call_later', 'wrong_number', 'refused'];

    protected $fillable = [
        'company_id', 'tracking', 'dms_url', 'dms_status', 'vendor_name',
        'customer_name', 'customer_phone', 'customer_address', 'amount',
        'booked_on', 'sorted_for', 'area_id', 'staff_id', 'result', 'reason',
        'sureness', 'seen', 'days_waited', 'chosen_by', 'is_open',
        'call_result', 'call_note', 'called_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'sureness' => 'float',
        'booked_on' => 'date:Y-m-d',
        'sorted_for' => 'date:Y-m-d',
        'days_waited' => 'integer',
        'is_open' => 'boolean',
        'called_at' => 'datetime',
    ];

    public function area(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class, 'area_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
