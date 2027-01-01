<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One parcel and the rider the DMS shows it given to.
 *
 * Upserted on (company_id, package_number): a parcel that moves from "out with
 * Ram" to "delivered by Ram" updates in place, and one handed to a second rider
 * keeps the first in `previous_rider_name`.
 */
class DmsRiderAssignment extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'sync_log_id',
        'package_number',
        'rider_name',
        'rider_key',
        'staff_id',
        'previous_rider_name',
        'vendor_name',
        'customer_name',
        'customer_phone',
        'customer_address',
        'package_type',
        'branch',
        'status',
        'cod_amount',
        'created_date',
        'delivery_date',
        'assigned_date',
        'is_delivered',
        'cod_group',
        'daily_collection_id',
        'taken_back_on',
        'earlier_amount',
        'later_amount',
        'amount_changed_at',
        'raw',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'cod_amount' => 'decimal:2',
        'created_date' => 'date:Y-m-d',
        'delivery_date' => 'date:Y-m-d',
        'assigned_date' => 'date:Y-m-d',
        'is_delivered' => 'boolean',
        'taken_back_on' => 'date:Y-m-d',
        'earlier_amount' => 'decimal:2',
        'later_amount' => 'decimal:2',
        'amount_changed_at' => 'datetime',
        'raw' => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
