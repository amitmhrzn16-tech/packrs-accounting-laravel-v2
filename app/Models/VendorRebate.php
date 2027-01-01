<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One vendor's approved rebate for one month, with the figures it was approved on. */
class VendorRebate extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'month', 'vendor_key', 'vendor_name', 'parcels', 'charges', 'unit', 'rate', 'amount',
        'approved_by', 'approved_at', 'given_on', 'given_note', 'given_by'];

    protected $casts = ['month' => 'date:Y-m-d', 'parcels' => 'integer', 'charges' => 'float', 'rate' => 'float', 'amount' => 'float',
        'approved_at' => 'datetime', 'given_on' => 'date:Y-m-d'];

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
