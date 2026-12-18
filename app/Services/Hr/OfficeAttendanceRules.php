<?php

namespace App\Services\Hr;

use App\Models\Company;
use App\Models\Staff;
use App\Support\GeoDistance;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The office attendance rules, in one place: where you must be, when you are
 * due, and how much lateness costs.
 *
 * Every one of these answers costs somebody money — a late check-in halves the
 * day's pay through `paid_factor` — so they are decided here and not spread
 * across a controller, a console command and a screen that each round the
 * clock slightly differently.
 *
 * Two deliberate asymmetries:
 *
 *  - Riders are exempt. They work wherever the parcels are, so no geofence and
 *    no timing penalty. They may still check in at the office pin; it is simply
 *    never demanded of them.
 *  - Nothing is enforced that has not been configured. A company with no pin
 *    set is not geofenced, and a staff member with no shift times is never
 *    late. The alternative — an empty setting locking everybody out of their
 *    own attendance — fails in the direction that stops people working.
 */
class OfficeAttendanceRules
{
    public function __construct(private readonly Company $company) {}

    public static function for(Company $company): self
    {
        return new self($company);
    }

    /** Does this person have to be at the office, and be on time? */
    public function appliesTo(Staff $staff): bool
    {
        return (bool) $staff->requires_office_checkin;
    }

    /** The pin, or null when the company has not set one. */
    public function officePin(): ?array
    {
        if ($this->company->office_lat === null || $this->company->office_lng === null) {
            return null;
        }

        return [
            'lat' => (float) $this->company->office_lat,
            'lng' => (float) $this->company->office_lng,
            'radius_m' => (int) ($this->company->office_radius_m ?: 200),
        ];
    }

    /**
     * The wall clock this company keeps.
     *
     * Everything a person reads off a clock — a shift that starts at 10:00, a
     * check-in stamped on a row, the date a day belongs to — is local. The app
     * itself runs on UTC, which is right for timestamps and useless for
     * deciding whether somebody was late for work.
     */
    public function timezone(): string
    {
        // The company owns this; see Company::timezoneName().
        return $this->company->timezoneName();
    }

    /** Now, on that clock. */
    public function now(): Carbon
    {
        return Carbon::now($this->timezone());
    }

    /** Any instant, moved onto that clock. */
    public function local(CarbonInterface $moment): Carbon
    {
        return Carbon::parse($moment)->setTimezone($this->timezone());
    }

    public function graceMinutes(): int
    {
        return (int) ($this->company->attendance_grace_minutes ?? 20);
    }

    /**
     * The due time for a staff member, their own if set and the company's
     * otherwise. Null means nobody ever said, so nothing is late.
     */
    public function dueAt(Staff $staff, string $which, CarbonInterface $on): ?Carbon
    {
        $time = $which === 'in'
            ? ($staff->check_in_time ?? $this->company->default_check_in_time)
            : ($staff->check_out_time ?? $this->company->default_check_out_time);

        if (! $time) {
            return null;
        }

        // 10:00 means ten in the morning where the office is, so the due moment
        // is built on the local day and in the local zone. Built in UTC it
        // would land 5 hours 45 minutes out in Kathmandu, and everybody would
        // be punctual until the middle of the afternoon.
        $clock = Carbon::parse((string) $time);
        $localDay = $this->local($on);

        return Carbon::create(
            $localDay->year,
            $localDay->month,
            $localDay->day,
            (int) $clock->format('H'),
            (int) $clock->format('i'),
            0,
            $this->timezone(),
        );
    }

    /**
     * Minutes late past the grace period, or 0 when within it (or unscheduled).
     * Arriving at 10:20 on a 10:00 start with 20 minutes' grace is not late;
     * 10:21 is one minute late.
     */
    public function minutesLate(Staff $staff, CarbonInterface $arrivedAt): int
    {
        $due = $this->dueAt($staff, 'in', $arrivedAt);
        // Nobody is late for a day they were not due in.
        if (! $due || ! $this->isWorkingDay($arrivedAt, $staff)) {
            return 0;
        }

        $arrived = $this->local($arrivedAt);
        $cutoff = $due->copy()->addMinutes($this->graceMinutes());

        return $arrived->greaterThan($cutoff)
            ? (int) ceil($cutoff->diffInSeconds($arrived) / 60)
            : 0;
    }

    /** Minutes gone before the grace window opens, or 0 when they stayed. */
    public function minutesEarly(Staff $staff, CarbonInterface $leftAt): int
    {
        $due = $this->dueAt($staff, 'out', $leftAt);
        if (! $due || ! $this->isWorkingDay($leftAt, $staff)) {
            return 0;
        }

        $left = $this->local($leftAt);
        $cutoff = $due->copy()->subMinutes($this->graceMinutes());

        return $left->lessThan($cutoff)
            ? (int) ceil($left->diffInSeconds($cutoff) / 60)
            : 0;
    }

    /** Does lateness halve the day, or is it only written down? */
    public function lateHalvesTheDay(): bool
    {
        return ($this->company->late_action ?? 'half_day') === 'half_day';
    }

    /**
     * Overtime earned by a day, in minutes, before anybody has approved it.
     *
     * Two ways of counting, chosen by the company: time past the finish of the
     * shift, or time worked beyond a number of hours. Arriving early earns
     * nothing under the first. A company may also count everything worked on a
     * person's day off, whichever way it counts the rest. Whatever is left after the minimum is rounded
     * down and then capped, in that order, so the cap is never exceeded.
     *
     * Only people who keep office hours have overtime: a rider's day has no
     * finish to run past.
     */
    public function overtimeMinutes(Staff $staff, CarbonInterface $in, CarbonInterface $out): int
    {
        $mode = $this->company->overtime_mode ?? 'off';
        if ($mode === 'off' || ! $this->appliesTo($staff)) {
            return 0;
        }

        // Read off the clock to the minute, so 18:29:50 is 18:29.
        $in = $this->local($in)->startOfMinute();
        $out = $this->local($out)->startOfMinute();
        if ($out->lessThanOrEqualTo($in)) {
            return 0;
        }

        if ($this->company->overtime_all_on_off_days && ! $this->isWorkingDay($in, $staff)) {
            $extra = (int) $in->diffInMinutes($out);
        } elseif ($mode === 'daily_hours') {
            $extra = (int) $in->diffInMinutes($out)
                - (int) round((float) ($this->company->overtime_daily_hours ?? 8) * 60);
        } else {
            $due = $this->dueAt($staff, 'out', $in);
            if (! $due) {
                return 0;
            }
            // Somebody who only came in after the finish has worked since they
            // arrived, not since the finish.
            $extra = (int) ($in->greaterThan($due) ? $in : $due)->diffInMinutes($out, false);
        }

        if ($extra <= 0 || $extra < (int) ($this->company->overtime_min_minutes ?? 30)) {
            return 0;
        }

        $step = (int) ($this->company->overtime_round_minutes ?? 15);
        if ($step > 0) {
            $extra = intdiv($extra, $step) * $step;
        }

        $cap = $this->company->overtime_max_minutes;

        return $cap === null ? $extra : min($extra, (int) $cap);
    }

    /** Metres between a fix and the office pin, or null with no pin set. */
    public function metresFromOffice(float $lat, float $lng): ?float
    {
        $pin = $this->officePin();
        if (! $pin) {
            return null;
        }

        return GeoDistance::haversineKm($lat, $lng, $pin['lat'], $pin['lng']) * 1000;
    }

    /**
     * A fix this vague proves nothing, so no more slack is given past it. Set
     * where it is because a phone answering from wifi and cell towers alone is
     * commonly accurate to a few hundred metres and occasionally to a
     * kilometre; beyond that the circle covers half the city and would let
     * somebody check in from home.
     */
    public const MAX_ACCURACY_SLACK_M = 1000;

    /**
     * Close enough to count as "at the office".
     *
     * True when no pin is configured — see the class note: an unset pin means
     * the rule is off, not that everybody fails it.
     *
     * A phone does not report a point, it reports a circle, and inside an
     * office building that circle is often wider than the geofence itself. So
     * the fix is treated as "at the office" when its circle reaches the
     * allowed radius, not only when its centre does. Measuring the centre
     * alone turned people standing at their own desk away, which is the
     * expensive kind of wrong: it stops somebody working, and the half day it
     * costs them is earned by their building's walls.
     *
     * Slack is capped, so this stays a tolerance and does not become an
     * exemption.
     */
    public function isAtOffice(?float $lat, ?float $lng, ?float $accuracyM = null): bool
    {
        $pin = $this->officePin();
        if (! $pin) {
            return true;
        }
        if ($lat === null || $lng === null) {
            return false;
        }

        $metres = GeoDistance::haversineKm($lat, $lng, $pin['lat'], $pin['lng']) * 1000;

        return $metres <= $pin['radius_m'] + $this->accuracySlack($accuracyM);
    }

    /** How far a fix's own uncertainty is allowed to widen the geofence. */
    public function accuracySlack(?float $accuracyM): float
    {
        if ($accuracyM === null || $accuracyM <= 0) {
            return 0.0;
        }

        return min($accuracyM, (float) self::MAX_ACCURACY_SLACK_M);
    }

    /**
     * ISO-8601 weekdays (1 Mon … 7 Sun) off: the person's own when they have
     * them, otherwise the days the office is shut.
     */
    public function weeklyOffDays(?Staff $staff = null): array
    {
        $days = $staff?->weekly_off_days ?? $this->company->weekly_off_days;

        // Saturday, which is the weekend here, until a company says otherwise.
        if (! is_array($days)) {
            return [6];
        }

        return array_values(array_filter(array_map('intval', $days), fn ($d) => $d >= 1 && $d <= 7));
    }

    public function isWorkingDay(CarbonInterface $date, ?Staff $staff = null): bool
    {
        return ! in_array((int) $this->local($date)->isoWeekday(), $this->weeklyOffDays($staff), true);
    }
}
