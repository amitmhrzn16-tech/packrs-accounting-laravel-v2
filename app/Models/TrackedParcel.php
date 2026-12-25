<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Where a parcel is, under one phone on it. Read from the DMS for the website; feeds no books. */
class TrackedParcel extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['id', 'company_id', 'package_number', 'phone', 'dms_id'];

    protected $casts = [
        'changed_on' => 'date:Y-m-d',
        'since' => 'date:Y-m-d',
        'booked_on' => 'date:Y-m-d',
        'journey' => 'array',
        'log_due' => 'boolean',
        'log_read_on' => 'date:Y-m-d',
    ];
}
