<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * On-hand stock at a vendor's shop, as at the last pull.
 *
 * Reference data, never a posting. A snapshot rather than a movement: the shop
 * sends what it holds now, so `captured_at` is part of the fact — a row with no
 * timestamp reads as current stock when it may be a month old.
 */
class VendorShopStockItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'vendor_id', 'external_id',
        'product_name', 'sku', 'variation_names', 'status',
        'quantity', 'unit_cost', 'unit_price', 'value_cost', 'value_retail',
        'captured_at', 'raw',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'value_cost' => 'decimal:2',
        'value_retail' => 'decimal:2',
        'captured_at' => 'datetime',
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

    public function scopeForVendor(Builder $query, string $vendorId): Builder
    {
        return $query->where('vendor_id', $vendorId);
    }

    /** Stock actually on the shelf. Zero and negative rows are noise in a valuation. */
    public function scopeOnHand(Builder $query): Builder
    {
        return $query->where('quantity', '>', 0);
    }
}
