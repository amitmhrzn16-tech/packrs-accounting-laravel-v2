<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Company extends Model
{
    use HasUuids;

    protected $fillable = [
        'name', 'pan_vat', 'fiscal_year_start', 'currency',
        'opening_balance', 'logo_url', 'slack_webhook_url',
        'is_archived', 'created_by_id',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'is_archived' => 'boolean',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'company_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function companyUsers()
    {
        return $this->hasMany(CompanyUser::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function categories()
    {
        return $this->hasMany(Category::class);
    }

    public function bankAccounts()
    {
        return $this->hasMany(BankAccount::class);
    }

    public function staff()
    {
        return $this->hasMany(Staff::class);
    }

    public function vendors()
    {
        return $this->hasMany(Vendor::class);
    }

    public function codCashouts()
    {
        return $this->hasMany(CodCashout::class);
    }
}
