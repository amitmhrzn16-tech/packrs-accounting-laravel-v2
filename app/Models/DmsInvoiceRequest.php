<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One press of Generate: what was asked of the DMS, and what came of it. */
class DmsInvoiceRequest extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'vendor_name', 'parcels', 'state', 'number', 'note', 'created_by'];

    protected $casts = ['parcels' => 'array'];
}
