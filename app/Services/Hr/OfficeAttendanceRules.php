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
        return $this->company->timezone ?: config('app.timezone', 'UTC');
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
        if (! $due) {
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
        if (! $due) {
            return 0;
        }

        $left = $this->local($leftAt);
        $cutoff = $due->copy()->subMinutes($this->graceMinutes());

        return $left->lessThan($cutoff)
            ? (int) ceil($left->diffInSeconds($cutoff) / 60)
            : 0;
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
     * Close enough to count as "at the office".
     *
     * True when no pin is configured — see the class note: an unset pin means
     * the rule is off, not that everybody fails it.
     */
    public function isAtOffice(?float $lat, ?float $lng): bool
    {
        $pin = $this->officePin();
        if (! $pin) {
            return true;
        }
        if ($lat === null || $lng === null) {
            return false;
        }

        return GeoDistance::haversineKm($lat, $lng, $pin['lat'], $pin['lng']) * 1000 <= $pin['radius_m'];
    }

    /** ISO-8601 weekdays (1 Mon … 7 Sun) the office is shut. */
    public function weeklyOffDays(): array
    {
        $days = $this->company->weekly_off_days;

        // Saturday, which is the weekend here, until a company says otherwise.
        if (! is_array($days)) {
            return [6];
        }

        return array_values(array_filter(array_map('intval', $days), fn ($d) => $d >= 1 && $d <= 7));
    }

    public function isWorkingDay(CarbonInterface $date): bool
    {
        return ! in_array((int) $this->local($date)->isoWeekday(), $this->weeklyOffDays(), true);
    }
}
