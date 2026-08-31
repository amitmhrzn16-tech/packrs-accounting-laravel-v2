<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An order as a vendor's shop system reports it.
 *
 * Reference data, never a posting — see the migration for why. Its job is to
 * let a settlement be traced back to the order that earned it, and to let a
 * shop's own figures be compared against what the courier actually delivered
 * and paid over.
 */
class VendorShopOrder extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'vendor_id',
        'order_serial_no',
        'order_type',
        'source',
        'status',
        'payment_method',
        'payment_status',
        'order_date',
        'subtotal',
        'discount',
        'tax',
        'shipping_charge',
        'total',
        'cod_amount',
        'customer_name',
        'customer_phone',
        'package_number',
        'raw',
    ];

    protected $casts = [
        'order_date' => 'date:Y-m-d',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'tax' => 'decimal:2',
        'shipping_charge' => 'decimal:2',
        'total' => 'decimal:2',
        'cod_amount' => 'decimal:2',
        'raw' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * The parcel this order went out on, if we have it.
     *
     * Joined either way round: the shop may know the package number before we
     * see the parcel, or the DMS may carry the order reference before the shop
     * tells us anything. Whichever arrives first, the pair finds each other.
     */
    public function package(): ?DmsPackage
    {
        return DmsPackage::withoutGlobalScopes()
            ->where('company_id', $this->company_id)
            ->where(fn ($q) => $q
                ->when($this->package_number, fn ($w) => $w->where('package_number', $this->package_number))
                ->orWhere('order_ref', $this->order_serial_no))
            ->first();
    }

    /**
     * Stamp this order's number onto the parcel that carried it.
     *
     * The join has two halves and either may arrive first. When the shop knows
     * the package number but the DMS never carried an order reference, this is
     * the only moment the pair can be married up — so it runs however the order
     * reached us, pushed or pulled, and not only on the push that happened to
     * be written first.
     *
     * Only fills a blank: a reference the courier already recorded is theirs,
     * and the shop's copy is not evidence enough to overwrite it.
     *
     * @return int parcels that gained a reference
     */
    public function linkPackage(): int
    {
        if (! $this->package_number) {
            return 0;
        }

        return DmsPackage::withoutGlobalScopes()
            ->where('company_id', $this->company_id)
            ->where('package_number', $this->package_number)
            ->whereNull('order_ref')
            ->update(['order_ref' => $this->order_serial_no]);
    }

    /** Orders the shop expects the courier to collect money for. */
    public function scopeCod(Builder $query): Builder
    {
        return $query->where('cod_amount', '>', 0);
    }

    public function scopeForVendor(Builder $query, string $vendorId): Builder
    {
        return $query->where('vendor_id', $vendorId);
    }
}
