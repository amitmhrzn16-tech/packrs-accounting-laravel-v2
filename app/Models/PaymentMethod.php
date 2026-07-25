<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentMethod extends Model
{
    protected $fillable = [
        'company_id',
        'key',
        'label',
        'bank_account_id',
        'opening_balance',
        'is_active',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /** The real bank account this channel maps to, if any. */
    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }
}
