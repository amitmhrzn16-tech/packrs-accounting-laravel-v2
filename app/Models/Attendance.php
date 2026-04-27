<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Attendance extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'attendance';

    protected $fillable = [
        'company_id', 'staff_id', 'date',
        'status', 'half_day_period',
        'check_in', 'check_out', 'hours',
        'paid_factor', 'leave_request_id',
        'notes', 'marked_by',
    ];

    protected $casts = [
        'date' => 'date',
        'hours' => 'decimal:2',
        'paid_factor' => 'decimal:2',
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
}
