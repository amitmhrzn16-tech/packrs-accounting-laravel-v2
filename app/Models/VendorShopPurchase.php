<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A purchase bill as a vendor's shop system reports it.
 *
 * Reference data, never a posting. Its job is the cost side: COD tells us what
 * a vendor sold and the DMS what was delivered, and neither knows what the
 * goods cost — so margin was a question this system could not answer at all.
 */
class VendorShopPurchase extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'vendor_id', 'external_id', 'reference_no',
        'supplier_external_id', 'supplier_name',
        'date', 'status', 'payment_status',
        'total', 'total_quantity', 'note', 'product_names', 'raw',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'total' => 'decimal:2',
        'total_quantity' => 'integer',
        'product_names' => 'array',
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

    /** The supplier this was bought from, when that list has been pulled too. */
    public function supplier(): ?VendorShopSupplier
    {
        if (! $this->supplier_external_id) {
            return null;
        }

        return VendorShopSupplier::where('company_id', $this->company_id)
            ->where('vendor_id', $this->vendor_id)
            ->where('external_id', $this->supplier_external_id)
            ->first();
    }

    public function scopeForVendor(Builder $query, string $vendorId): Builder
    {
        return $query->where('vendor_id', $vendorId);
    }
}
