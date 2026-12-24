<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One parcel as the evening count for vendors knows it. */
class VendorParcel extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'package_number', 'vendor_key', 'status', 'since', 'is_open', 'new_on', 'delivered_on', 'cod'];

    protected $casts = [
        'since' => 'date:Y-m-d',
        'is_open' => 'boolean',
        'new_on' => 'date:Y-m-d',
        'delivered_on' => 'date:Y-m-d',
        'cod' => 'float',
    ];
}
