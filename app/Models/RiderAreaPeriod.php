<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One stretch of days a rider held an area. With no last day, they hold it now. */
class RiderAreaPeriod extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'staff_id', 'area_id', 'from_date', 'to_date'];

    protected $casts = ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d'];

    /**
     * Write down the areas a rider holds from today.
     *
     * The first areas a rider is given cover everything they delivered before,
     * because that is what they were read from. Later ones start today.
     *
     * @param  list<string>  $areaIds
     */
    public static function change(Staff $staff, array $areaIds, string $today): void
    {
        $areaIds = array_values(array_unique($areaIds));
        $open = self::where('staff_id', $staff->id)->whereNull('to_date')->get();
        $first = ! self::where('staff_id', $staff->id)->exists();

        foreach ($open as $period) {
            if (in_array($period->area_id, $areaIds, true)) {
                continue;
            }
            // Put right the same day it was set: the wrong one never happened.
            if ($period->created_at->toDateString() === now()->toDateString()) {
                $first = $first || $period->from_date === null;
                $period->delete();
            } else {
                $period->update(['to_date' => date('Y-m-d', strtotime($today.' -1 day'))]);
            }
        }

        foreach (array_diff($areaIds, $open->pluck('area_id')->all()) as $areaId) {
            self::create([
                'company_id' => $staff->company_id,
                'staff_id' => $staff->id,
                'area_id' => $areaId,
                'from_date' => $first ? null : $today,
            ]);
        }
    }
}
