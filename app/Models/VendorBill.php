<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Delivery charges a vendor owes, because its COD did not cover them.
 *
 * Whether it is paid is never written down here. It is read from what paid
 * it, so a rejected income entry or a deleted cashout opens the bill again.
 */
class VendorBill extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    /** Marks the income entry that a payment writes. */
    public const SOURCE = 'vendor_bill';

    protected $fillable = [
        'company_id', 'bill_no', 'vendor_name', 'billed_on', 'amount', 'lines',
        'transaction_id', 'cod_cashout_id', 'cancelled_at', 'cancel_reason', 'created_by',
    ];

    protected $casts = [
        'billed_on' => 'date:Y-m-d',
        'amount' => 'float',
        'lines' => 'array',
        'cancelled_at' => 'datetime',
    ];

    public function invoices(): HasMany
    {
        return $this->hasMany(DmsInvoice::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_id');
    }

    public function cashout(): BelongsTo
    {
        return $this->belongsTo(CodCashout::class, 'cod_cashout_id');
    }

    /** @return 'open'|'paid'|'taken_off'|'cancelled' */
    public function state(): string
    {
        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            $this->payment !== null && $this->payment->status !== 'rejected' => 'paid',
            $this->cashout !== null && $this->cashout->status !== 'cancelled' && $this->isOn($this->cashout) => 'taken_off',
            default => 'open',
        };
    }

    /** What its line on a cashout is called. */
    public function label(): string
    {
        return "Delivery bill {$this->bill_no}";
    }

    private function isOn(CodCashout $cashout): bool
    {
        return collect($cashout->extra_charges)->contains(fn ($l) => str_contains((string) ($l['label'] ?? ''), $this->bill_no));
    }
}
