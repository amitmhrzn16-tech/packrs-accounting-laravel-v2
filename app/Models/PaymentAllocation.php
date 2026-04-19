<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentAllocation extends Model
{
    protected $fillable = [
        'payment_id', 'allocatable_type', 'allocatable_id', 'amount_applied',
    ];

    protected $casts = [
        'amount_applied' => 'decimal:4',
    ];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function allocatable()
    {
        return $this->morphTo();
    }
}
