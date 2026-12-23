<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One stretch of days a rider held an area. */
class RiderAreaPeriod extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'staff_id', 'area_id', 'from_date', 'to_date'];

    protected $casts = ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d'];

    /**
     * Write down that a rider moves to an area today.
     *
     * The first area a rider is given covers everything they delivered before,
     * because that is what it was read from. Every later one starts today.
     */
    public static function change(Staff $staff, ?string $areaId, string $today): void
    {
        $open = self::where('staff_id', $staff->id)->whereNull('to_date')->first();
        if ($open?->area_id === $areaId && $open !== null) {
            return;
        }

        $first = ! self::where('staff_id', $staff->id)->exists();

        if ($open) {
            // Put right the same day it was set: the wrong one never happened.
            if ($open->created_at->toDateString() === now()->toDateString()) {
                $first = $open->from_date === null;
                $open->delete();
            } else {
                $open->update(['to_date' => date('Y-m-d', strtotime($today.' -1 day'))]);
            }
        }

        if ($areaId !== null) {
            self::create([
                'company_id' => $staff->company_id,
                'staff_id' => $staff->id,
                'area_id' => $areaId,
                'from_date' => $first ? null : $today,
            ]);
        }
    }
}
