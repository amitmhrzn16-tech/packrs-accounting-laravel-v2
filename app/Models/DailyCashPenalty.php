<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DailyCashPenalty extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'daily_cash_penalties';

    protected $fillable = [
        'company_id', 'staff_id',
        'missed_date', 'period_year', 'period_month',
        'miss_index', 'tier', 'amount',
        'status', 'notes', 'created_by',
    ];

    protected $casts = [
        'missed_date' => 'date',
        'period_year' => 'integer',
        'period_month' => 'integer',
        'miss_index' => 'integer',
        'tier' => 'integer',
        'amount' => 'decimal:2',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
}
