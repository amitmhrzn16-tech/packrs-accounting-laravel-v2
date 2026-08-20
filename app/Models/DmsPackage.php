<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One package as reported by the DMS — the source of truth the aggregate
 * `dms_synced_transactions` rows are derived from.
 *
 * Rows are upserted on (company_id, package_number), so a package that moves
 * from "Ready to Dispatch" to "Delivered" between two syncs updates in place
 * and keeps its history of one row.
 */
class DmsPackage extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'sync_log_id',
        'package_number',
        'order_ref',
        'vendor_name',
        'vendor_ref',
        'dms_vendor_account_id',
        'customer_name',
        'customer_phone',
        'customer_address',
        'branch',
        'package_type',
        'status',
        'cod_amount',
        'delivery_charge',
        'rider_name',
        'rider_ref',
        'created_date',
        'delivery_date',
        'raw',
    ];

    protected $casts = [
        'cod_amount' => 'decimal:2',
        'delivery_charge' => 'decimal:2',
        'created_date' => 'date:Y-m-d',
        'delivery_date' => 'date:Y-m-d',
        'raw' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendorAccount(): BelongsTo
    {
        return $this->belongsTo(DmsVendorAccount::class, 'dms_vendor_account_id');
    }

    public function syncLog(): BelongsTo
    {
        return $this->belongsTo(DmsSyncLog::class, 'sync_log_id');
    }

    /**
     * Delivered packages only — the ones whose COD has actually been collected.
     * A delivery date is the structural signal; status strings vary between DMS
     * installs and can't be relied on alone.
     */
    public function scopeDelivered(Builder $query): Builder
    {
        return $query->whereNotNull('delivery_date');
    }

    public function scopeForDate(Builder $query, string $date): Builder
    {
        return $query->whereDate('delivery_date', $date);
    }

    public function scopeForCompany(Builder $query, string $companyId): Builder
    {
        return $query->where('company_id', $companyId);
    }
}
