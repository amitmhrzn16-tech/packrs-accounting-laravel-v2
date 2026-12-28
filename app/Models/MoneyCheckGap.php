<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing the money check found that does not agree. A question, not a charge. */
class MoneyCheckGap extends Model
{
    use HasUuids;

    /** COD the DMS shows delivered, against what the rider handed in. */
    public const HANDOVER = 'handover';

    /** A rider's Fonepay, against Fonepay's own mails and the bank statement. */
    public const FONEPAY = 'fonepay';

    /** Every Fonepay payment, against the bank statement. */
    public const SETTLED = 'settled';

    /** Transfers entered into the bank, against its statement. */
    public const TRANSFER = 'transfer';

    /** Vendor cashouts, against the payments on the statement. */
    public const CASHOUT = 'cashout';

    /** CorporatePAY transfers that were started, against the bank statement. */
    public const PAYOUT = 'payout';

    protected $fillable = [
        'company_id', 'kind', 'gap_key', 'what', 'subject', 'staff_id', 'date', 'expected', 'found', 'difference',
        'detail', 'first_seen_at', 'last_seen_at', 'cleared_at', 'explained_at', 'explained_by', 'explanation',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'expected' => 'float',
        'found' => 'float',
        'difference' => 'float',
        'detail' => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'cleared_at' => 'datetime',
        'explained_at' => 'datetime',
    ];

    public function explainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'explained_by');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('cleared_at');
    }
}
