<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A movement on a vendor's COD account.
 *
 * Sign convention: positive increases what we owe the vendor, negative reduces
 * it. So collected COD is positive, our commission and any cashout are
 * negative, and the running balance is a plain SUM.
 *
 * Entries are keyed by `dedupe_key` so re-running a sync for a date replaces
 * that date's entries instead of double-counting them.
 */
class DmsVendorLedgerEntry extends Model
{
    use HasUuids;

    public const TYPE_COD_COLLECTED = 'cod_collected';

    public const TYPE_COMMISSION = 'commission';

    public const TYPE_CASHOUT = 'cashout';

    public const TYPE_ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'company_id',
        'dms_vendor_account_id',
        'vendor_name',
        'date',
        'entry_type',
        'amount',
        'package_count',
        'source',
        'source_id',
        'transaction_id',
        'description',
        'dedupe_key',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'package_count' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendorAccount(): BelongsTo
    {
        return $this->belongsTo(DmsVendorAccount::class, 'dms_vendor_account_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function scopeForVendor(Builder $query, string $vendorName): Builder
    {
        return $query->where('vendor_name', $vendorName);
    }

    /**
     * Outstanding COD payable to a vendor: everything collected, less our
     * commission and anything already paid out.
     */
    public static function balanceFor(string $companyId, string $vendorName): float
    {
        return (float) static::where('company_id', $companyId)
            ->where('vendor_name', $vendorName)
            ->sum('amount');
    }
}
