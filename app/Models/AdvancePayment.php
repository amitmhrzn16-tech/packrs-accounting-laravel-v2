<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdvancePayment extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    protected $fillable = [
        'company_id',
        'staff_id',
        'amount',
        'date',
        'reason',
        'payment_method',
        'recovered_amount',
        'status',
        'approved_by',
        'approved_at',
        'created_by',
        'recovery_deadline',
        'interest_rate',
        'monthly_deduction',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'date' => 'date',
        'recovered_amount' => 'decimal:2',
        'interest_rate' => 'decimal:2',
        'monthly_deduction' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['recovered', 'remaining', 'staff_name'];

    public function getRecoveredAttribute(): float
    {
        return (float) ($this->attributes['recovered_amount'] ?? 0);
    }

    public function getRemainingAttribute(): float
    {
        return max(0.0, (float) $this->amount - (float) ($this->attributes['recovered_amount'] ?? 0));
    }

    public function getStaffNameAttribute(): ?string
    {
        return $this->relationLoaded('staff') ? optional($this->staff)->name : null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function advanceRecoveries(): HasMany
    {
        return $this->hasMany(AdvanceRecovery::class, 'advance_id');
    }
}
