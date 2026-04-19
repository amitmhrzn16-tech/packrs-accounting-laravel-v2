<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    protected $fillable = [
        'journal_entry_id',
        'line_no',
        'account_id',
        'debit',
        'credit',
        'debit_base',
        'credit_base',
        'memo',
        'analytic_tags',
    ];

    protected $casts = [
        'debit' => 'decimal:4',
        'credit' => 'decimal:4',
        'debit_base' => 'decimal:4',
        'credit_base' => 'decimal:4',
        'analytic_tags' => 'array',
    ];

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
