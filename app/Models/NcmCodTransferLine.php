<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One order inside a COD settlement: what NCM collected on it, what it kept,
 * and what it paid us. The lines of the statement behind a settlement total.
 */
class NcmCodTransferLine extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'ncm_cod_transfer_id', 'ncm_order_id',
        'reference', 'customer_name', 'cod', 'charge', 'net',
    ];

    protected $casts = [
        'cod' => 'decimal:2',
        'charge' => 'decimal:2',
        'net' => 'decimal:2',
    ];

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(NcmCodTransfer::class, 'ncm_cod_transfer_id');
    }
}
