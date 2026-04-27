<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class LeaveRequest extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'leave_requests';

    protected $fillable = [
        'company_id', 'staff_id',
        'start_date', 'end_date',
        'is_half_day', 'half_day_period', 'days_count',
        'leave_type', 'reason',
        'status', 'review_comment',
        'reviewed_by', 'reviewed_at',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'is_half_day' => 'boolean',
        'days_count' => 'decimal:2',
        'reviewed_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
