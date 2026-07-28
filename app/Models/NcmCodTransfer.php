<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
    ];

    protected $casts = [
        'transfer_date' => 'date',
        'amount' => 'decimal:2',
        'orders_count' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
