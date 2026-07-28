<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One NCM order, normalised. `raw` keeps the untouched payload so a field we
 * mapped to the wrong key can be recovered without re-fetching from NCM.
 */
class NcmOrder extends Model
{
    use HasUuids;

    /** Money NCM is holding: delivered to the customer, not yet paid out. */
    public const BUCKET_COD_PENDING = 'cod_pending';

    /** Paid out by NCM — this is what reconciles against a COD cashout. */
    public const BUCKET_RELEASED = 'released';

    /** Still moving; COD not collected yet, so not receivable. */
    public const BUCKET_IN_TRANSIT = 'in_transit';

    /** Cancelled / returned — never becomes receivable. */
    public const BUCKET_CANCELLED = 'cancelled';

    /** Status string we could not classify. Surfaced so it can be mapped. */
    public const BUCKET_UNKNOWN = 'unknown';

    protected $fillable = [
        'company_id',
        'sync_log_id',
        'ncm_order_id',
        'vendor_order_ref',
        'customer_name',
        'customer_phone',
        'customer_address',
        'pickup_branch',
        'destination_branch',
        'cod_amount',
        'delivery_charge',
        'other_charges',
        'payable_amount',
        'ncm_status',
        'payment_bucket',
        'order_date',
        'delivered_at',
        'released_at',
        'raw',
        'cod_cashout_id',
        'match_status',
    ];

    protected $casts = [
        'cod_amount' => 'decimal:2',
        'delivery_charge' => 'decimal:2',
        'other_charges' => 'decimal:2',
        'payable_amount' => 'decimal:2',
        'order_date' => 'date',
        'delivered_at' => 'date',
        'released_at' => 'date',
        'raw' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function codCashout(): BelongsTo
    {
        return $this->belongsTo(CodCashout::class, 'cod_cashout_id');
    }

    /** Buckets that represent money NCM owes or has paid — cancelled is not one. */
    public function scopeReceivable(Builder $query): Builder
    {
        return $query->whereIn('payment_bucket', [self::BUCKET_COD_PENDING, self::BUCKET_RELEASED]);
    }
}
