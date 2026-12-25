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
    ];

    protected $casts = ['paid_at' => 'datetime', 'amount' => 'float', 'sure' => 'boolean', 'checked' => 'boolean'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(OnlineOrder::class, 'online_order_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
