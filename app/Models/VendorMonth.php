<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Every vendor's parcels of one month, as the DMS's COD report counts them. One row per company and month. */
class VendorMonth extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'month', 'lines', 'read_at', 'tried_at', 'problem'];

    /** vendor's name key => [parcels, cancelled, delivery charges] */
    protected $casts = ['month' => 'date:Y-m-d', 'lines' => 'array', 'read_at' => 'datetime', 'tried_at' => 'datetime'];
}
