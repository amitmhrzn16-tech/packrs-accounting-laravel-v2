<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LiabilityEntry extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'liability_entries';

    protected $fillable = [
        'company_id',
        'type',
        'counterparty',
        'payment_method',
        'amount',
        'date',
        'due_date',
        'interest_rate',
        'description',
        'status',
        'journal_entry_id',
        'repay_journal_entry_id',
        'paid_amount',
        'paid_date',
        'paid_payment_method',
        'created_by',
    ];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date',
        'paid_date' => 'date',
        'amount' => 'decimal:2',
        'interest_rate' => 'decimal:2',
        'paid_amount' => 'decimal:2',
    ];

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(LiabilityRepayment::class, 'liability_entry_id');
    }
}
