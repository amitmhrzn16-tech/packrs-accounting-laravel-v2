<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id', 'payment_no', 'payment_date',
        'party_type', 'party_id', 'method', 'amount',
        'currency_id', 'exchange_rate', 'bank_account_id',
        'reference_no', 'memo', 'journal_entry_id', 'created_by',
    ];

    protected $casts = [
        'payment_date' => 'date',
        'amount' => 'decimal:4',
        'exchange_rate' => 'decimal:10',
    ];

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function allocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function party()
    {
        return $this->morphTo(__FUNCTION__, 'party_type', 'party_id');
    }
}
