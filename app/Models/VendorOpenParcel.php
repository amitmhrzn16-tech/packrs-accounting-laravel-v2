<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A parcel that was still open at the last evening read, and since when it has its status. */
class VendorOpenParcel extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'package_number', 'vendor_key', 'status', 'since'];

    protected $casts = ['since' => 'date:Y-m-d'];
}
