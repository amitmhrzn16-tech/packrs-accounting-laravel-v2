<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecurringEntry extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'type',
        'amount',
        'category_id',
        'frequency',
        'next_run_date',
        'is_active',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'next_run_date' => 'date',
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }
}
