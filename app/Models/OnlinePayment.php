<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One Fonepay payment to a shop, as Fonepay's own mail tells it. */
class OnlinePayment extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'reference', 'paid_at', 'amount', 'payer', 'remark', 'online_order_id', 'sure', 'checked', 'transaction_id', 'covered_by',
        'refund', 'refund_by', 'refund_paid_on', 'refund_transaction_id', 'refund_paid_transaction_id',
    ];

    protected $casts = [
        'paid_at' => 'datetime', 'amount' => 'float', 'sure' => 'boolean', 'checked' => 'boolean', 'refund' => 'float', 'refund_paid_on' => 'date',
    ];

    /** The entries that hold this money: the sale, and what goes back to the customer. @return list<string> */
    public function entryIds(): array
    {
        return array_values(array_filter([$this->transaction_id, $this->refund_transaction_id]));
    }

    /** The sheet speaks of a refund, and nobody has said how much. */
    public function refundOpen(): bool
    {
        return $this->refund === null && (bool) $this->order?->refund_noted;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(OnlineOrder::class, 'online_order_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
