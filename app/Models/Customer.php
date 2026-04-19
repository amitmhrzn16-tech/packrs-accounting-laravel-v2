<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id', 'code', 'name', 'pan', 'email', 'phone',
        'billing_address', 'shipping_address', 'currency_id',
        'payment_terms_days', 'credit_limit', 'opening_balance',
        'tax_treatment', 'default_ar_account_id', 'is_active', 'notes',
    ];

    protected $casts = [
        'credit_limit' => 'decimal:4',
        'opening_balance' => 'decimal:4',
        'payment_terms_days' => 'integer',
        'is_active' => 'boolean',
    ];

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }
}
