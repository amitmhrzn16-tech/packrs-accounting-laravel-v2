<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Staff extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'staff';

    protected $table = 'staff';

    protected $fillable = [
        'company_id', 'name', 'phone', 'email', 'position',
        'salary', 'join_date', 'is_active', 'created_by',
        'designation', 'emergency_contact', 'bank_name',
        'bank_account', 'address', 'notes',
    ];

    protected $casts = [
        'salary' => 'decimal:2',
        'join_date' => 'date',
        'is_active' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function salaryPayments()
    {
        return $this->hasMany(SalaryPayment::class);
    }

    public function advances()
    {
        return $this->hasMany(AdvancePayment::class);
    }

    public function dailyCash()
    {
        return $this->hasMany(DailyCashPayment::class);
    }
}
