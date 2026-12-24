<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use App\Services\Hr\InactiveStaffAttendance;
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
        'requires_office_checkin', 'check_in_time', 'check_out_time', 'weekly_off_days',
        'salary', 'join_date', 'left_on', 'is_active', 'created_by',
        'designation', 'emergency_contact', 'bank_name',
        'bank_account', 'address', 'permanent_address', 'citizenship_no', 'notes',
        'password', 'can_login', 'last_login_at',
        'is_relief_rider',
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected static function booted(): void
    {
        // Every way somebody is made inactive — the staff form, an import, a
        // direct update — passes through here. What happens next depends on
        // the company setting; with it off, this does nothing.
        static::updated(function (self $staff) {
            if ($staff->wasChanged('is_active') && ! $staff->is_active) {
                InactiveStaffAttendance::whenDeactivated($staff);
            }
        });
    }

    protected $casts = [
        'salary' => 'decimal:2',
        'join_date' => 'date',
        'left_on' => 'date',
        'is_active' => 'boolean',
        'can_login' => 'boolean',
        'requires_office_checkin' => 'boolean',
        'is_relief_rider' => 'boolean',
        'weekly_off_days' => 'array',
        'password' => 'hashed',
        'last_login_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /** The areas a rider holds now. Changed through RiderAreaPeriod::change. */
    public function areas()
    {
        return $this->belongsToMany(DeliveryArea::class, 'rider_area_periods', 'staff_id', 'area_id')
            ->wherePivotNull('to_date')
            ->orderBy('delivery_areas.name');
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

    /**
     * Still on the attendance sheet on this date.
     *
     * `left_on` is the last working day, so it is inclusive: somebody who left
     * on the 20th belongs on the 20th's sheet and on none after it. A row with
     * no leaving date has not left.
     *
     * Only about the sheet. `is_active` is a separate question with separate
     * consequences — a login, the staff list, new pickers — and the two are
     * asked together where both matter rather than folded into one here.
     */
    public function scopeWorkingOn($query, string $date)
    {
        return $query->where(
            fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $date)
        );
    }

    /** Whether this person had already left by the given date. */
    public function hadLeftBy(string $date): bool
    {
        return $this->left_on !== null && $this->left_on->toDateString() < $date;
    }
}
