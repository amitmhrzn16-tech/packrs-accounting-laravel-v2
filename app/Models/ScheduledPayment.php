<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledPayment extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    protected $fillable = [
        'company_id',
        'vendor_id',
        'amount',
        'frequency',
        'payment_day',
        'start_date',
        'next_run_date',
        'end_date',
        'payment_method',
        'description',
        'status',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'start_date' => 'date',
        'next_run_date' => 'date',
        'end_date' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['payment_days'];

    /**
     * Returns the set of scheduled weekdays as an array. Stored as a comma-
     * separated list in payment_day for MySQL simplicity.
     *
     * @return string[]
     */
    public function getPaymentDaysAttribute(): array
    {
        $raw = (string) ($this->attributes['payment_day'] ?? '');
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
