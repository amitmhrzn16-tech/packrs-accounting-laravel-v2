<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A supplier as a vendor's shop system holds it.
 *
 * Reference data, never a posting — see the migration. Distinct from our own
 * `vendors` table on purpose: this is who the VENDOR buys from, not who the
 * courier delivers for, and merging the two would put a shop's suppliers into
 * the courier's payables.
 */
class VendorShopSupplier extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'vendor_id', 'external_id',
        'name', 'company_name', 'email', 'phone',
        'address', 'city', 'state', 'country', 'raw',
    ];

    protected $casts = ['raw' => 'array'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function scopeForVendor(Builder $query, string $vendorId): Builder
    {
        return $query->where('vendor_id', $vendorId);
    }
}
