<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use App\Support\CashoutInvoiceNumber;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'marketing_synced_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
