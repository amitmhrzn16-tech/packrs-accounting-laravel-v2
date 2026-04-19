<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepreciationSchedule extends Model
{
    protected $fillable = [
        'asset_id', 'fiscal_period_id', 'scheduled_date',
        'amount', 'book_value_after',
        'is_posted', 'journal_entry_id', 'posted_at',
    ];

    protected $casts = [
        'scheduled_date' => 'date',
        'amount' => 'decimal:4',
        'book_value_after' => 'decimal:4',
        'is_posted' => 'boolean',
        'posted_at' => 'datetime',
    ];

    public function asset()
    {
        return $this->belongsTo(FixedAsset::class);
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
