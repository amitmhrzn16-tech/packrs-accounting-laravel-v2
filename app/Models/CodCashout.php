<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use App\Services\Dms\Invoices\CancelledCharges;
use App\Services\Dms\Invoices\VendorHolds;
use App\Support\CashoutInvoiceNumber;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CodCashout extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    /**
     * Every settlement gets a quotable document number as soon as it exists.
     * Assigned after insert rather than before, so a failed create can't burn
     * a number out of the sequence.
     */
    protected static function booted(): void
    {
        static::created(function (CodCashout $cashout) {
            CashoutInvoiceNumber::assign($cashout);
        });
        // One that settles nothing any more keeps nothing back either.
        static::updated(function (CodCashout $cashout) {
            if ($cashout->wasChanged('status') && $cashout->status === 'cancelled') {
                VendorHolds::drop($cashout);
            }
            if ($cashout->wasChanged('cancellation_charges')) {
                CancelledCharges::changed($cashout);
            }
        });
        static::deleted(fn (CodCashout $cashout) => VendorHolds::drop($cashout));
    }

    protected $fillable = [
        'company_id',
        'invoice_no',
        'vendor_name',
        'staff_id',
        'date',
        'collection_amount',
        'cashout_amount',
        'commission',
        'total_cod_payment',
        'inside_valley_charges',
        'outside_valley_charges',
        'banking_charges',
        'cancellation_charges',
        'additional_charges',
        'additional_charges_label',
        'extra_charges',
        'payment_method',
        'payment_lines',
        'reference_no',
        'description',
        'status',
        'approved_by',
        'approved_at',
        'attachment_url',
        'created_by',
    ];

    protected $casts = [
        'date' => 'date',
        'collection_amount' => 'decimal:2',
        'cashout_amount' => 'decimal:2',
        'commission' => 'decimal:2',
        'total_cod_payment' => 'decimal:2',
        'inside_valley_charges' => 'decimal:2',
        'outside_valley_charges' => 'decimal:2',
        'banking_charges' => 'decimal:2',
        'cancellation_charges' => 'decimal:2',
        'additional_charges' => 'decimal:2',
        'payment_lines' => 'array',
        'extra_charges' => 'array',
        'marketing_synced_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Figures derived on the way out, so every reader agrees on the payout.
     *
     * `net_payable` rather than each screen doing its own arithmetic on
     * cashout_amount — which is how a drafted settlement came to read as zero
     * in two places at once.
     */
    protected $appends = ['net_payable'];

    /**
     * What the courier owes the vendor for this settlement.
     *
     * cashout_amount where it holds something, because that is the figure
     * somebody entered and agreed. But a settlement drafted by the DMS sync
     * never gets one: that path writes the collection and the commission off
     * the panel's package list and leaves cashout_amount at its default of 0.
     * Every screen read that column directly, so a drafted settlement showed a
     * payable of nothing — on Payables, and in the COD Cashout page's own
     * pending total. Money owed, displayed as zero, in the two places somebody
     * would look to find out how much.
     *
     * So where it is absent the figure is derived the same way the entry form
     * derives it: the COD taken, less commission and every charge. Identical
     * arithmetic to `netCashout` on the form, which is what gets saved as
     * cashout_amount when somebody fills the settlement in — so the drafted
     * figure and the entered one mean the same thing.
     *
     * Never below zero: charges exceeding the collection means a settlement
     * mid-entry or miskeyed, and a negative payable is not a thing the courier
     * is owed back.
     */
    public function getNetPayableAttribute(): float
    {
        $entered = (float) ($this->cashout_amount ?? 0);
        if (abs($entered) > 0.001) {
            return round($entered, 2);
        }

        // total_cod_payment is what the form fills in; the DMS draft writes
        // collection_amount. Either can be the one that holds the COD taken.
        $collected = (float) ($this->total_cod_payment ?? 0);
        if ($collected <= 0) {
            $collected = (float) ($this->collection_amount ?? 0);
        }

        $charges = (float) ($this->commission ?? 0)
            + (float) ($this->inside_valley_charges ?? 0)
            + (float) ($this->outside_valley_charges ?? 0)
            + (float) ($this->banking_charges ?? 0)
            + (float) ($this->cancellation_charges ?? 0)
            + (float) ($this->additional_charges ?? 0);

        return round(max(0, $collected - $charges), 2);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** The DMS invoices this pays. Usually one. */
    public function dmsInvoices(): HasMany
    {
        return $this->hasMany(DmsInvoice::class);
    }

    /** COD kept back from this cashout, still held or released since. */
    public function holds(): HasMany
    {
        return $this->hasMany(VendorHold::class)->standing();
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
