<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the shop's trial balance, as at the last pull.
 *
 * Reference data, never a posting. Keyed on the shop's account code rather than
 * its row id: the code is what a person reconciling quotes, and it survives the
 * shop rebuilding its chart.
 */
class VendorShopAccount extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'vendor_id', 'code', 'name', 'type',
        'debit', 'credit', 'balance', 'captured_at',
    ];

    protected $casts = [
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
        'balance' => 'decimal:2',
        'captured_at' => 'datetime',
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
}
