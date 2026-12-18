<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use App\Services\Hr\AttendanceFigures;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Attendance extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'attendance';

    /** Set by FingerprintAttendance while it writes a row it owns. */
    public bool $writtenByDevice = false;

    protected static function booted(): void
    {
        // Every way a day can be recorded — the device, the app, the sheet, a
        // change request — passes through here, so late and overtime cannot
        // depend on which one was used.
        static::saving(fn (self $att) => AttendanceFigures::refresh($att));
    }

    protected $fillable = [
        'company_id', 'staff_id', 'date',
        'status', 'half_day_period',
        'check_in', 'check_out', 'hours',
        'paid_factor', 'leave_request_id',
        'notes', 'marked_by', 'source',
        'checked_in_at', 'checked_out_at', 'distance_km',
        'check_in_lat', 'check_in_lng',
        'last_lat', 'last_lng', 'last_location_at',
    ];

    protected $casts = [
        'date' => 'date',
        'hours' => 'decimal:2',
        'late_minutes' => 'integer',
        'overtime_minutes' => 'integer',
        'overtime_approved_minutes' => 'integer',
        'overtime_reviewed_at' => 'datetime',
        'paid_factor' => 'decimal:2',
        'checked_in_at' => 'datetime',
        'checked_out_at' => 'datetime',
        'distance_km' => 'decimal:3',
        'check_in_lat' => 'decimal:7',
        'check_in_lng' => 'decimal:7',
        'last_lat' => 'decimal:7',
        'last_lng' => 'decimal:7',
        'last_location_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    public function leaveRequest()
    {
        return $this->belongsTo(LeaveRequest::class);
    }

    public function marker()
    {
        return $this->belongsTo(User::class, 'marked_by');
    }

    public function locationPings()
    {
        return $this->hasMany(RiderLocationPing::class);
    }
}
