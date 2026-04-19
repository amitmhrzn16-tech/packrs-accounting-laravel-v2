<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Bill extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id', 'vendor_id', 'bill_no', 'vendor_bill_no',
        'bill_date', 'due_date', 'status',
        'currency_id', 'exchange_rate',
        'subtotal', 'discount_total', 'tax_total', 'total',
        'paid_total', 'balance',
        'pan_of_vendor', 'memo',
        'journal_entry_id', 'voided_at', 'void_reason',
        'created_by',
    ];

    protected $casts = [
        'bill_date' => 'date',
        'due_date' => 'date',
        'exchange_rate' => 'decimal:10',
        'subtotal' => 'decimal:4',
        'discount_total' => 'decimal:4',
        'tax_total' => 'decimal:4',
        'total' => 'decimal:4',
        'paid_total' => 'decimal:4',
        'balance' => 'decimal:4',
        'voided_at' => 'datetime',
    ];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function lines()
    {
        return $this->hasMany(BillLine::class)->orderBy('line_no');
    }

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
        return $this->morphMany(PaymentAllocation::class, 'allocatable');
    }
}
