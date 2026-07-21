<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RiderLocationPing extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'staff_id', 'attendance_id',
        'lat', 'lng', 'accuracy', 'segment_km', 'recorded_at',
    ];

    protected $casts = [
        'lat' => 'decimal:7',
        'lng' => 'decimal:7',
        'accuracy' => 'decimal:2',
        'segment_km' => 'decimal:3',
        'recorded_at' => 'datetime',
    ];

    public function attendance()
    {
        return $this->belongsTo(Attendance::class);
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
}
