<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What one vendor's DMS invoice would hold if it were made when this was read. */
class DmsReadyVendor extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'vendor_name', 'parcels', 'cod', 'charges', 'read_at'];

    protected $casts = ['parcels' => 'integer', 'cod' => 'float', 'charges' => 'float', 'read_at' => 'datetime'];
}
