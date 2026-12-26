<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One vendor invoice as the DMS last showed it, and the cashout that pays it. */
class DmsInvoice extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'number', 'vendor_name', 'issued_on', 'parcels', 'cod', 'pickup_charge',
        'inside_charge', 'outside_charge', 'paid_in_dms', 'cod_cashout_id', 'made_here', 'vendor_bill_id', 'gone_at', 'read_at',
    ];

    protected $casts = [
        'issued_on' => 'date:Y-m-d',
        'parcels' => 'integer',
        'cod' => 'float',
        'pickup_charge' => 'float',
        'inside_charge' => 'float',
        'outside_charge' => 'float',
        'paid_in_dms' => 'boolean',
        'made_here' => 'boolean',
        'gone_at' => 'datetime',
        'read_at' => 'datetime',
    ];

    public function cashout(): BelongsTo
    {
        return $this->belongsTo(CodCashout::class, 'cod_cashout_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    /** What the DMS's own invoice ends on: the COD less its three charges. */
    public function total(): float
    {
        return round($this->cod - $this->pickup_charge - $this->inside_charge - $this->outside_charge, 2);
    }

    /** What the vendor owes when its charges are more than its COD. */
    public function owed(): float
    {
        return max(0, -$this->total());
    }

    public function charges(): float
    {
        return round($this->pickup_charge + $this->inside_charge + $this->outside_charge, 2);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return $this->only([
            'id', 'number', 'vendor_name', 'parcels', 'cod', 'pickup_charge',
            'inside_charge', 'outside_charge', 'paid_in_dms', 'cod_cashout_id',
        ]) + [
            'issued_on' => $this->issued_on->toDateString(),
            'total' => $this->total(),
            'gone' => $this->gone_at !== null,
        ];
    }
}
