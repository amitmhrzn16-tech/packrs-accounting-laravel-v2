<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiabilityRepayment extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'liability_entry_id',
        'amount',
        'paid_date',
        'payment_method',
        'journal_entry_id',
        'created_by',
    ];

    protected $casts = [
        'paid_date' => 'date',
        'amount' => 'decimal:2',
    ];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(LiabilityEntry::class, 'liability_entry_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
