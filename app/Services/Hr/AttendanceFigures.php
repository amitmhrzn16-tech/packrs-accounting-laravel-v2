<?php

namespace App\Services\Hr;

use App\Models\Attendance;
use App\Models\Staff;
use Illuminate\Support\Carbon;

/**
 * Keeps a day's late and overtime minutes in step with its times.
 *
 * Runs whenever an attendance row is saved, and does something only when the
 * times or the kind of day changed. A row whose times stand keeps the figures
 * it was given, so a new rule applies from the next day recorded and never
 * rewrites a month that has been looked at.
 */
class AttendanceFigures
{
    public static function refresh(Attendance $att): void
    {
        $timesChanged = self::minute($att->check_in) !== self::minute($att->getOriginal('check_in'))
            || self::minute($att->check_out) !== self::minute($att->getOriginal('check_out'));
        $statusChanged = $att->status !== $att->getOriginal('status');

        if ($att->exists && ! $timesChanged && ! $statusChanged) {
            return;
        }

        // A person changed what the device (or the nightly sweep) had written,
        // so the day is theirs now and the next punch must not undo it. Saving
        // the whole sheet with nothing changed does not count.
        if ($att->exists && ! $att->writtenByDevice && in_array(
            $att->source, [FingerprintAttendance::SOURCE, FingerprintAttendance::ASSUMED_ABSENT], true,
        )) {
            $att->source = null;
        }

        [$late, $overtime] = self::figures($att);
        $att->late_minutes = $late;

        // Decided overtime stands until the figure itself moves; then whoever
        // approved it has to look again.
        if ($overtime !== (int) $att->overtime_minutes) {
            $att->overtime_minutes = $overtime;
            $att->overtime_status = $overtime > 0 ? 'pending' : null;
            $att->overtime_approved_minutes = null;
            $att->overtime_reviewed_by = null;
            $att->overtime_reviewed_at = null;
        }
    }

    /** @return array{0: int, 1: int} late and overtime minutes */
    private static function figures(Attendance $att): array
    {
        $in = self::minute($att->check_in);
        if ($in === null || in_array($att->status, ['absent', 'leave'], true)) {
            return [0, 0];
        }

        $staff = Staff::with('company')->find($att->staff_id);
        if (! $staff?->company) {
            return [0, 0];
        }

        $rules = OfficeAttendanceRules::for($staff->company);
        if (! $rules->appliesTo($staff)) {
            return [0, 0];
        }

        $day = $att->date->format('Y-m-d');
        $arrived = Carbon::parse("{$day} {$in}", $rules->timezone());
        // The stored instant has the seconds the clock time lost, and lateness
        // is charged on them. Only while the two agree: HR edits the clock time.
        if ($att->checked_in_at && $rules->local($att->checked_in_at)->format('Y-m-d H:i') === "{$day} {$in}") {
            $arrived = $rules->local($att->checked_in_at);
        }

        $out = self::minute($att->check_out);

        return [
            $rules->minutesLate($staff, $arrived),
            $out === null ? 0 : $rules->overtimeMinutes(
                $staff, $arrived, Carbon::parse("{$day} {$out}", $rules->timezone()),
            ),
        ];
    }

    /** "10:05" from "10:05", "10:05:00" or nothing. */
    private static function minute(mixed $time): ?string
    {
        return $time ? substr((string) $time, 0, 5) : null;
    }
}
