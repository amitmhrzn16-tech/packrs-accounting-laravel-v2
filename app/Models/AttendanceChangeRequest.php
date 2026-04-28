<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AttendanceChangeRequest extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'attendance';

    protected $fillable = [
        'company_id', 'attendance_id', 'requested_by',
        'requested_changes', 'reason',
        'status', 'reviewed_by', 'reviewed_at', 'review_comment',
    ];

    protected $casts = [
        'requested_changes' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function attendance()
    {
        return $this->belongsTo(Attendance::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
