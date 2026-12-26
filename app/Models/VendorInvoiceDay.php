<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The weekdays one vendor's DMS invoice is usually made on, as learnt. */
class VendorInvoiceDay extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'vendor_name', 'days', 'invoices', 'last_issued_on', 'every_days'];

    protected $casts = ['days' => 'array', 'invoices' => 'integer', 'every_days' => 'integer', 'last_issued_on' => 'date:Y-m-d'];
}
