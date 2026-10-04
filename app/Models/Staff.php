<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Staff extends Authenticatable
{
    use HasApiTokens, HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'staff';

    protected $table = 'staff';

    protected $fillable = [
        'company_id', 'name', 'phone', 'email', 'position',
        'requires_office_checkin', 'check_in_time', 'check_out_time',
        'salary', 'join_date', 'is_active', 'created_by',
        'designation', 'emergency_contact', 'bank_name',
        'bank_account', 'address', 'permanent_address', 'citizenship_no', 'notes',
        'password', 'can_login', 'last_login_at',
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected $casts = [
        'salary' => 'decimal:2',
        'join_date' => 'date',
        'is_active' => 'boolean',
        'can_login' => 'boolean',
        'requires_office_checkin' => 'boolean',
        'password' => 'hashed',
        'last_login_at' => 'datetime',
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

    public function dailyCollections()
    {
        return $this->hasMany(DailyCollection::class);
    }

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }
}
