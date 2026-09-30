<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One COD settlement batch paid out by NCM, read from the vendor portal's COD
 * Transfers report. This is the record of money actually received — the half
 * the reconciliation never had.
 */
class NcmCodTransfer extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'cod_id', 'transfer_date', 'orders_count',
        'amount', 'match_status', 'cod_cashout_id',
        'details_synced_at', 'orders_matched',
    ];

    protected $casts = [
        'transfer_date' => 'date',
        'amount' => 'decimal:2',
        'orders_count' => 'integer',
        'orders_matched' => 'integer',
        'details_synced_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** The orders this settlement paid for — the statement behind the total. */
    public function lines(): HasMany
    {
        return $this->hasMany(NcmCodTransferLine::class, 'ncm_cod_transfer_id');
    }
}
