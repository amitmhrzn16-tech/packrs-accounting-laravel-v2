<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry from the shop's own ledger.
 *
 * Reference data, never a posting — and this is the table where that rule
 * matters most. These rows ARE double-entry, so copying them into our journals
 * would look reasonable and would state the vendor's books twice: once from
 * their ledger and once from ours, drifting apart from the first edit either
 * side makes.
 *
 * What they are for is comparison. A courier settlement we recorded should
 * appear in the shop's ledger too; a month where it does not is the thing
 * nobody could see before.
 */
class VendorShopJournal extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'vendor_id', 'external_id',
        'reference', 'date', 'memo', 'amount', 'source', 'balanced', 'lines', 'raw',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'balanced' => 'boolean',
        'lines' => 'array',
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

    /** Entries a person typed in. Everything else was raised by a document. */
    public function scopeManual(Builder $query): Builder
    {
        return $query->whereNull('source');
    }
}
