<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyCashPayment extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'daily_cash';

    /**
     * Categories that are COD coming in, as they are really spelt in the data:
     * `rider_collection` from the rider app, and "COD collection" from the
     * daily cash form, which is also where NCM's transfers go.
     */
    public const COD_IN_CATEGORIES = ['rider_collection', 'COD collection', 'cod_collection'];

    protected $fillable = [
        'company_id',
        'staff_id',
        'date',
        'amount',
        'category',
        'description',
        'lines',
        'payment_method',
        'reference_no',
        'status',
        'approved_by',
        'approved_at',
        'transaction_id',
        'created_by',
    ];

    protected $casts = [
        'date' => 'date',
        'amount' => 'decimal:2',
        'lines' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Surface the staff member's name as a top-level field so the API
     * carries `staff_name` (the shape the frontend tables expect)
     * without each consumer having to drill into the eager-loaded
     * relation.
     */
    protected $appends = ['staff_name'];

    public function getStaffNameAttribute(): ?string
    {
        $rel = $this->getRelationValue('staff');
        if ($rel) {
            return $rel->name;
        }

        return optional($this->staff()->first())->name;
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

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }
}
