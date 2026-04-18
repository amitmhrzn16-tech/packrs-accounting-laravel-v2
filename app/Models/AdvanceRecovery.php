<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvanceRecovery extends Model
{
    use HasUuids;

    protected $fillable = [
        'advance_id',
        'amount',
        'date',
        'notes',
        'recovered_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'date' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function advancePayment(): BelongsTo
    {
        return $this->belongsTo(AdvancePayment::class, 'advance_id');
    }

    public function recoveredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recovered_by', 'id');
    }
}
