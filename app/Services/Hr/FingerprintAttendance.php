<?php

namespace App\Services\Hr;

use App\Http\Controllers\Api\AttendanceController;
use App\Models\Attendance;
use App\Models\BiometricPunch;
use App\Models\Staff;
use Illuminate\Support\Carbon;

/**
 * Turns fingerprint punches into attendance.
 *
 * The first punch of the day is the check-in. The last is the check-out once it
 * is at least an hour later: people press two, three or four fingers in a row,
 * and those repeats are one arrival, not the start and end of a day. Every punch
 * stays stored; only what the attendance row takes from them changes.
 * The device only ever writes rows it owns (source = 'biometric'), or an absence
 * the nightly sweep assumed before the punches arrived: a day HR marked or
 * corrected by hand, or one the staff member checked into from the app, is left
 * exactly as it is. Lateness follows the same office rules as the app
 * check-in, so the same arrival costs the same whichever way it was recorded.
 */
class FingerprintAttendance
{
    public const SOURCE = 'biometric';

    /**
     * An absence nobody saw, only assumed for want of a check-in. The collector
     * may have been switched off that day, so punches that turn up later win.
     */
    public const ASSUMED_ABSENT = 'auto_absent';

    /** How long after the first punch another one can count as leaving. */
    public const MINUTES_BEFORE_CHECK_OUT = 60;

    /** Rebuild one staff member's attendance for one local date from punches. */
    public static function rebuild(string $staffId, string $date): void
    {
        $staff = Staff::with('company')->find($staffId);
        if (! $staff || $staff->hadLeftBy($date)) {
            return;
        }
        // An inactive person's punches stay stored but make no attendance,
        // when the company has asked for that.
        if (InactiveStaffAttendance::skipsDeviceAttendanceFor($staff)) {
            return;
        }

        $att = Attendance::where('staff_id', $staffId)->whereDateOn('date', $date)->first();
        if ($att && ! in_array($att->source, [self::SOURCE, self::ASSUMED_ABSENT], true)) {
            return;
        }

        $times = BiometricPunch::where('staff_id', $staffId)
            ->whereDateOn('punched_at', $date)
            ->orderBy('punched_at')
            ->pluck('punched_at');

        if ($times->isEmpty()) {
            // A punch was moved to someone else; take back what it made.
            if ($att?->source === self::SOURCE) {
                $att->delete();
            }

            return;
        }

        $rules = OfficeAttendanceRules::for($staff->company);
        $zone = $rules->timezone();
        $first = Carbon::parse($times->first()->format('Y-m-d H:i:s'), $zone);
        $last = Carbon::parse($times->last()->format('Y-m-d H:i:s'), $zone);
        // Anything sooner is a repeat at the reader, so the day stays open: no
        // check-out and no hours, rather than a day a few seconds long.
        $leftAt = $first->diffInSeconds($last) >= self::MINUTES_BEFORE_CHECK_OUT * 60 ? $last : null;

        if (! $att) {
            $att = new Attendance(['staff_id' => $staffId, 'date' => $date]);
            $att->company_id = $staff->company_id;
        }
        $att->source = self::SOURCE;
        $att->writtenByDevice = true;

        $att->status = 'present';
        $att->half_day_period = null;
        $att->paid_factor = AttendanceController::paidFactorFor('present');
        $att->checked_in_at = $first->copy()->utc();
        $att->check_in = $first->format('H:i');
        $att->checked_out_at = $leftAt?->copy()->utc();
        $att->check_out = $leftAt?->format('H:i');
        $att->hours = $leftAt ? round($first->diffInMinutes($leftAt) / 60, 2) : null;
        $att->notes = 'From the fingerprint device.';

        $lateBy = $rules->appliesTo($staff) ? $rules->minutesLate($staff, $first) : 0;
        if ($lateBy > 0) {
            if ($rules->lateHalvesTheDay()) {
                $att->status = 'half_day';
                $att->half_day_period = 'first_half';
                $att->paid_factor = AttendanceController::paidFactorFor('half_day');
            }
            $att->notes .= sprintf(
                ' Punched in %d minute%s late (due %s, %d-minute grace).',
                $lateBy,
                $lateBy === 1 ? '' : 's',
                $rules->dueAt($staff, 'in', $first)->format('H:i'),
                $rules->graceMinutes(),
            );
        }

        $att->save();
    }

    /** @param iterable<array{0: string, 1: string}> $pairs [staffId, date] */
    public static function rebuildMany(iterable $pairs): void
    {
        $seen = [];
        foreach ($pairs as [$staffId, $date]) {
            $key = $staffId.'|'.$date;
            if ($staffId && ! isset($seen[$key])) {
                $seen[$key] = true;
                self::rebuild($staffId, $date);
            }
        }
    }
}
