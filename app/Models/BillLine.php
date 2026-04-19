<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillLine extends Model
{
    protected $fillable = [
        'bill_id', 'line_no', 'item_id', 'description',
        'qty', 'unit_price', 'discount_percent', 'discount_amount',
        'tax_rate_id', 'tax_amount',
        'line_subtotal', 'line_total',
        'expense_account_id',
    ];

    protected $casts = [
        'qty' => 'decimal:4',
        'unit_price' => 'decimal:4',
        'discount_percent' => 'decimal:4',
        'discount_amount' => 'decimal:4',
        'tax_amount' => 'decimal:4',
        'line_subtotal' => 'decimal:4',
        'line_total' => 'decimal:4',
    ];

    public function bill()
    {
        return $this->belongsTo(Bill::class);
    }

    public function taxRate()
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function expenseAccount()
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }
}
