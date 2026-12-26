<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cancelled or return invoice of the DMS whose charge a cashout took off. */
class CashoutCancelledInvoice extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'cod_cashout_id', 'vendor_name', 'number', 'issued_on', 'charge'];

    protected $casts = ['issued_on' => 'date:Y-m-d', 'charge' => 'float'];

    public function cashout(): BelongsTo
    {
        return $this->belongsTo(CodCashout::class, 'cod_cashout_id');
    }
}
