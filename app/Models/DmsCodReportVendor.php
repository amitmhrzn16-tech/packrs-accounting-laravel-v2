<?php

namespace App\Models;

use App\Services\Dms\ScrapingDmsClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One vendor's line of the DMS panel's COD report, for one date range.
 */
class DmsCodReportVendor extends Model
{
    use HasUuids;

    protected $table = 'dms_cod_report_vendors';

    protected $guarded = ['id'];

    protected $casts = [
        'from_date' => 'date:Y-m-d',
        'to_date' => 'date:Y-m-d',
        'last_package_created_date' => 'date:Y-m-d',
        'total_packages' => 'integer',
        'total_cancelled_packages' => 'integer',
        'total_ongoing_packages' => 'integer',
        'total_left_for_invoice' => 'integer',
        'total_invoiced_packages' => 'integer',
        'total_release_cod_amount' => 'float',
        'total_ongoing_cod_amount' => 'float',
        'total_ready_to_bill_amount' => 'float',
        'total_invoiced_amount' => 'float',
        'total_delivery_charges_earned' => 'float',
        'total_pending_delivery_charges' => 'float',
        'total_actual_payment_to_be_collected' => 'float',
        'raw' => 'array',
        'fetched_at' => 'datetime',
    ];

    /** @return list<string> */
    public static function countColumns(): array
    {
        return ScrapingDmsClient::COD_REPORT_COUNTS;
    }

    /** @return list<string> */
    public static function amountColumns(): array
    {
        return ScrapingDmsClient::COD_REPORT_AMOUNTS;
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
