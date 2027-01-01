<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One vendor's DMS invoices of a month: how many parcels, and what their delivery cost. */
class VendorChargeMonth extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'month', 'vendor_key', 'vendor_name', 'parcels', 'inside_charge', 'outside_charge', 'invoices', 'listed_at'];

    protected $casts = ['month' => 'date:Y-m-d', 'parcels' => 'integer', 'inside_charge' => 'float', 'outside_charge' => 'float', 'invoices' => 'array', 'listed_at' => 'datetime'];

    public function charges(): float
    {
        return round($this->inside_charge + $this->outside_charge, 2);
    }
}
