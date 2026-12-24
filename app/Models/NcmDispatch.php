<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A parcel the app would have sent with NCM by itself. Practice only: neither the DMS nor NCM hears of it. */
class NcmDispatch extends Model
{
    use HasUuids;

    public const NCM = 'ncm';

    public const OTHER = 'other';

    protected $fillable = ['company_id', 'tracking', 'vendor_name', 'town', 'day', 'went'];

    protected $casts = ['day' => 'date:Y-m-d'];
}
