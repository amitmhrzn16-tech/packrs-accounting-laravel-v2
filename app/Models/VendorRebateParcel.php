<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One invoiced parcel of a vendor that gets a rebate, as the DMS shows it. */
class VendorRebateParcel extends Model
{
    use HasUuids;

    /** Outside the valley, until its own page says whether it went to the branch or to the door. */
    public const OUTSIDE = 'outside';

    /** How often a parcel's page is tried before somebody has to look. */
    public const TRIES = 3;

    protected $fillable = ['company_id', 'month', 'vendor_key', 'number', 'page', 'invoice', 'invoiced_on', 'kind', 'town', 'customer', 'phone', 'address', 'cod', 'weight',
        'created_on', 'delivered_at', 'charge', 'charge_shared', 'delivered', 'read_at', 'tries'];

    protected $casts = ['month' => 'date:Y-m-d', 'invoiced_on' => 'date:Y-m-d', 'created_on' => 'date:Y-m-d', 'delivered_at' => 'datetime', 'read_at' => 'datetime',
        'cod' => 'float', 'weight' => 'float', 'charge' => 'float', 'charge_shared' => 'boolean', 'delivered' => 'boolean', 'tries' => 'integer'];
}
