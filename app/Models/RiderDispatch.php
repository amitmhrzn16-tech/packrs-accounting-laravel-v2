<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A parcel the app would have given a rider by itself. Practice only: the DMS never hears of it. */
class RiderDispatch extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'tracking', 'staff_id', 'area_id', 'sureness', 'day'];

    protected $casts = ['day' => 'date:Y-m-d', 'sureness' => 'float'];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class, 'area_id');
    }
}
