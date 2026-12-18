<?php

namespace App\Services\Hr;

use App\Models\Company;
use App\Models\Staff;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a monthly salary comes to once attendance is taken into account.
 *
 * One sum for the salary screen and both HR reports, so they cannot disagree.
 * Every day of the period is paid or it is not: payable plus deduction is the
 * salary, give or take the rounding of the daily rate.
 */
class AttendancePay
{
    /**
     * @param  Collection  $records  this person's attendance rows in the period
     * @return array{working_days: int, per_day_rate: float, paid_days: float, days_off: int, unpaid_days: float, payable: float, deduction: float, absent_days: int, fine: float}
     */
    public static function for(Company $company, Staff $staff, Collection $records, CarbonInterface $from, CarbonInterface $to): array
    {
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $rate = $days > 0 ? round((float) $staff->salary / $days, 2) : 0.0;
        $paid = (float) $records->sum('paid_factor');
        $off = $records->where('status', 'weekend')->count()
            + self::unmarkedDaysOff($company, $staff, $records, $from, $to);
        $unpaid = round(max(0, $days - $paid - $off), 2);
        $payable = round(($paid + $off) * $rate, 2);
        $absent = $records->where('status', 'absent')->count();

        return [
            'working_days' => $days,
            'per_day_rate' => $rate,
            'paid_days' => $paid,
            'days_off' => $off,
            'unpaid_days' => $unpaid,
            'payable' => $payable,
            'deduction' => round($unpaid * $rate, 2),
            'absent_days' => $absent,
            'fine' => self::absenceFine($company, $absent, $rate, $payable),
        ];
    }

    /**
     * The fine for days absent without approved leave, kept apart from the
     * deduction so whoever pays the salary can see it and let it go.
     *
     * Only days recorded as absent count. Approving a leave request turns the
     * day into leave, which takes the fine away; a day nobody marked is unpaid
     * but has not been found to be anybody's fault. Never more than the pay
     * that is left.
     */
    private static function absenceFine(Company $company, int $absentDays, float $rate, float $payable): float
    {
        $each = match ($company->absence_fine_mode) {
            'amount' => (float) $company->absence_fine_value,
            'days' => (float) $company->absence_fine_value * $rate,
            default => 0.0,
        };

        return round(min($absentDays * $each, $payable), 2);
    }

    /**
     * Weekly days off nobody marked. A monthly salary covers them, so they are
     * not days somebody failed to work. A day off with a row — worked, or
     * marked by hand — is whatever its row says.
     *
     * Riders keep being paid by the days marked for them, unless they have been
     * given working days of their own. Days before somebody joined or after
     * they left are not theirs to be off.
     */
    private static function unmarkedDaysOff(Company $company, Staff $staff, Collection $records, CarbonInterface $from, CarbonInterface $to): int
    {
        $rules = OfficeAttendanceRules::for($company);
        if (! $rules->appliesTo($staff) && $staff->weekly_off_days === null) {
            return 0;
        }

        $off = $rules->weeklyOffDays($staff);
        $marked = $records->map(fn ($r) => $r->date->toDateString())->flip();
        $joined = $staff->join_date?->toDateString();
        $count = 0;

        for ($day = Carbon::parse($from->toDateString()); $day->toDateString() <= $to->toDateString(); $day->addDay()) {
            $date = $day->toDateString();
            if (in_array($day->isoWeekday(), $off, true)
                && ! $marked->has($date)
                && ($joined === null || $date >= $joined)
                && ! $staff->hadLeftBy($date)) {
                $count++;
            }
        }

        return $count;
    }
}
