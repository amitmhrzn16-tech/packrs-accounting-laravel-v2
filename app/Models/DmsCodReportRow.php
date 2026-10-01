<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One stored line of the DMS panel's COD report.
 *
 * @see \App\Services\Dms\DmsCodReportRow for the fetched, unsaved shape.
 */
class DmsCodReportRow extends Model
{
    use HasUuids;

    protected $table = 'dms_cod_report_rows';

    protected $fillable = [
        'company_id', 'package_no', 'vendor_ref', 'vendor_name', 'branch',
        'customer', 'date', 'status', 'cod_amount', 'charge', 'net_amount',
        'raw', 'fetched_range', 'fetched_at',
    ];

    protected $casts = [
        'date' => 'date',
        'cod_amount' => 'decimal:2',
        'charge' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'raw' => 'array',
        'fetched_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
