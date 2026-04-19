<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id', 'customer_id', 'invoice_no',
        'issue_date', 'due_date', 'status', 'invoice_type',
        'currency_id', 'exchange_rate',
        'subtotal', 'discount_total', 'tax_total', 'total',
        'paid_total', 'balance',
        'pan_of_customer', 'pan_of_company',
        'memo', 'terms',
        'journal_entry_id', 'voided_at', 'void_reason',
        'created_by',
    ];

    protected $casts = [
        'issue_date' => 'date',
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

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function lines()
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('line_no');
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function allocations()
    {
        return $this->morphMany(PaymentAllocation::class, 'allocatable');
    }
}
