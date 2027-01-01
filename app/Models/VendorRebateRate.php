<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A vendor whose rebate is its own amount and not the company's. Nought means it gets none. */
class VendorRebateRate extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'vendor_key', 'vendor_name', 'unit', 'rate'];

    protected $casts = ['rate' => 'float'];
}
