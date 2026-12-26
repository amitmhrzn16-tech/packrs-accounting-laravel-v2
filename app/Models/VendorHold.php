<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * COD kept back from a vendor's cashout, still owed to it.
 *
 * It is no charge and no income: the cashout it came off settles that much
 * less COD, and the rest is settled by the cashout that releases it. Whether
 * it was released is read from that cashout, so one that is rejected or
 * deleted leaves the money held again.
 */
class VendorHold extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    protected $fillable = [
        'company_id', 'vendor_name', 'cod_cashout_id', 'released_cashout_id', 'reference_no',
        'amount', 'reason', 'held_on', 'cancelled_at', 'created_by',
    ];

    protected $casts = [
        'amount' => 'float',
        'held_on' => 'date:Y-m-d',
        'cancelled_at' => 'datetime',
    ];

    public function cashout(): BelongsTo
    {
        return $this->belongsTo(CodCashout::class, 'cod_cashout_id');
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(CodCashout::class, 'released_cashout_id');
    }

    /** Taken off its cashout and not put back: held still, or released since. */
    public function scopeStanding(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /** @return 'held'|'released'|'cancelled' */
    public function state(): string
    {
        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            $this->release !== null && $this->release->status !== 'cancelled' => 'released',
            default => 'held',
        };
    }
}
