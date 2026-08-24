<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One notification we owe a vendor's shop, and the history of trying to send it.
 *
 * Rows are kept after they succeed: "we told them the parcel was delivered at
 * 14:02" is the answer to a question that gets asked months later, when the two
 * ledgers disagree and somebody needs to know which side heard what.
 */
class VendorShopWebhookDelivery extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    /** Accepted by the shop. Terminal. */
    public const STATUS_SENT = 'sent';

    /** Rejected or unreachable, and still inside its retry budget. */
    public const STATUS_FAILED = 'failed';

    /** Retries exhausted. Terminal, and it means somebody has to look. */
    public const STATUS_DEAD = 'dead';

    /**
     * Minutes to wait before attempt N+1.
     *
     * The first two are short because most failures are a deploy or a restart.
     * The tail is long because anything still failing after twenty minutes is a
     * wrong URL or a wrong secret, and hammering it just fills the log.
     */
    public const BACKOFF_MINUTES = [1, 5, 15, 60, 360];

    /** One more than the waits above — the last attempt is not followed by one. */
    public const MAX_ATTEMPTS = 6;

    protected $fillable = [
        'connection_id',
        'company_id',
        'vendor_id',
        'event',
        'dedupe_key',
        'subject_type',
        'subject_id',
        'payload',
        'status',
        'attempts',
        'next_attempt_at',
        'delivered_at',
        'http_status',
        'last_error',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'http_status' => 'integer',
        'next_attempt_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(IntegrationConnection::class, 'connection_id');
    }

    /** Rows the drain may send right now. */
    public function scopeDue(Builder $query): Builder
    {
        return $query
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_FAILED])
            ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }

    /** Not yet handed over, so still safe to withdraw. */
    public function scopeUnsent(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_FAILED]);
    }

    /** When to try again after the attempt that just failed, or null if that was the last. */
    public function nextBackoff(): ?Carbon
    {
        // Guarded on the count as well as the table, so shortening one without
        // the other can't leave a row retrying forever instead of going dead.
        if ($this->attempts >= self::MAX_ATTEMPTS) {
            return null;
        }

        $minutes = self::BACKOFF_MINUTES[$this->attempts - 1] ?? null;

        return $minutes === null ? null : now()->addMinutes($minutes);
    }
}
