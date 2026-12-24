<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A rider asked for one of their days to be read from the DMS again. */
class RiderDmsCheck extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'staff_id', 'date', 'requested_at', 'finished_at', 'error'];

    protected $casts = ['date' => 'date:Y-m-d', 'requested_at' => 'datetime', 'finished_at' => 'datetime'];
}
