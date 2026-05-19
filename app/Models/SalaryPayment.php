<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalaryPayment extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    protected $appends = ['staff_name'];

    protected $fillable = [
        'company_id',
        'staff_id',
        'month',
        'period_start',
        'period_end',
        'base_salary',
        'bonus',
        'deductions',
        'advance_deduction',
        'net_amount',
        'payment_method',
        'reference_no',
        'status',
        'paid_date',
        'created_by',
        'bonus_lines',
        'deduction_lines',
    ];

    protected $casts = [
        'base_salary' => 'decimal:2',
        'bonus' => 'decimal:2',
        'deductions' => 'decimal:2',
        'advance_deduction' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'paid_date' => 'date',
        'period_start' => 'date',
        'period_end' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'bonus_lines' => 'array',
        'deduction_lines' => 'array',
    ];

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

    protected function staffName(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->relationLoaded('staff') ? ($this->staff?->name) : null,
        );
    }
}
