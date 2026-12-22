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

    /** How the DMS's words for a delivered parcel begin. */
    private const DELIVERED_PREFIXES = ['delivered', 'verified', 'invoiced'];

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
     *
     * A delivery date is the structural signal and stays the first one. It is
     * not the only one, because not every report carries the column: the
     * panel's All Packages says "Delivered" in words and dates the row by
     * creation, so a fetch over a range has no delivery date to record and
     * stores none.
     *
     * Reading only the date there filed every delivered parcel as still in
     * flight. On a vendor's COD position that showed as 97 out for delivery,
     * nought collected, and a courier "holding" minus sixty-two lakh — the
     * settled total subtracted from a collected total of zero.
     *
     * Matched with a wildcard because the panel hangs a reference off it
     * ("Delivered # 24638"), and anchored at the start so "Delivery Return
     * Receive" — a parcel that came back and collected nothing — cannot match.
     * Verified and Invoiced are what the office turns Delivered into, so they
     * count the same way.
     */
    public function scopeDelivered(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNotNull('delivery_date');

            foreach (self::DELIVERED_PREFIXES as $word) {
                $q->orWhere('status', 'like', $word.'%');
            }
        });
    }

    /** Everything still carrying uncollected COD: the complement of delivered. */
    public function scopeStillInFlight(Builder $query): Builder
    {
        return $query->whereNull('delivery_date')
            ->where(function (Builder $q) {
                $q->whereNull('status')
                    ->orWhere(function (Builder $q2) {
                        foreach (self::DELIVERED_PREFIXES as $word) {
                            $q2->where('status', 'not like', $word.'%');
                        }
                    });
            });
    }

    public function scopeForDate(Builder $query, string $date): Builder
    {
        return $query->whereDateOn('delivery_date', $date);
    }

    public function scopeForCompany(Builder $query, string $companyId): Builder
    {
        return $query->where('company_id', $companyId);
    }
}
