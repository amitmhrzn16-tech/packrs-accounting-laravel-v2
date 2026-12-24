<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Where one parcel of a followed shop was when the DMS was last read. Feeds no books. */
class DmsParcelStatus extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    /** Kept to be searched by, not to be shown. */
    protected $hidden = ['id', 'company_id', 'dms_vendor_account_id', 'vendor_key', 'customer_phone'];

    protected $casts = [
        'amount' => 'float',
        'created_date' => 'date:Y-m-d',
        'read_at' => 'datetime',
    ];
}
