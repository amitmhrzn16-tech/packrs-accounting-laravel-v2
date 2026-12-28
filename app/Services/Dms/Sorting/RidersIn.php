<?php

namespace App\Services\Dms\Sorting;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\LeaveRequest;
use App\Models\Staff;
use Carbon\CarbonImmutable;

/** Which riders are in on a day, and which are away. A relief rider has no areas. */
final class RidersIn
{
    /**
     * @param  list<array{id: string, name: string, areas: list<string>, half: bool}>  $in
     * @param  list<array{id: string, name: string, areas: list<string>}>  $away
     */
    private function __construct(public readonly array $in, public readonly array $away) {}

    /** @param string|null $alsoAway a rider to count as away, to see what a leave would do */
    public static function on(Company $company, string $date, ?string $alsoAway = null): self
    {
        $riders = Staff::where('company_id', $company->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereHas('areas')->orWhere('is_relief_rider', true))
            ->workingOn($date)
            ->with('areas:delivery_areas.id,delivery_areas.name')
            ->orderBy('name')
            ->get(['id', 'name', 'is_relief_rider', 'weekly_off_days']);

        [$gone, $half] = self::notIn($company, $date, $riders);
        $in = $away = [];

        foreach ($riders as $r) {
            $row = [
                'id' => (string) $r->id, 'name' => (string) $r->name,
                'areas' => $r->is_relief_rider ? [] : $r->areas->map(fn ($a) => (string) $a->id)->all(),
            ];
            if ($row['id'] === $alsoAway || isset($gone[$row['id']])) {
                $away[] = $row;
            } else {
                $in[] = $row + ['half' => isset($half[$row['id']])];
            }
        }

        return new self($in, $away);
    }

    /**
     * Who of these is on leave, marked away or on their day off.
     *
     * @param  iterable<Staff>  $riders  with weekly_off_days
     * @return array{array<string, true>, array<string, true>} away, and in for half the day
     */
    public static function notIn(Company $company, string $date, iterable $riders): array
    {
        $leave = LeaveRequest::where('company_id', $company->id)
            ->where('status', 'approved')
            ->whereDateUpTo('start_date', $date)
            ->whereDateFrom('end_date', $date)
            ->get(['staff_id', 'is_half_day'])
            ->keyBy('staff_id');

        // Marked away by hand, without a leave request. Checking in beats both.
        $marked = Attendance::where('company_id', $company->id)
            ->whereDateOn('date', $date)
            ->get(['staff_id', 'status', 'checked_in_at'])
            ->keyBy('staff_id');

        $weekday = CarbonImmutable::parse($date)->dayOfWeekIso;
        $away = $half = [];

        foreach ($riders as $r) {
            $l = $leave->get($r->id);
            $m = $marked->get($r->id);
            // Their own days off only. The office being shut does not mean
            // nobody delivers.
            $offDays = is_array($r->weekly_off_days) ? $r->weekly_off_days : [];

            if ($m?->checked_in_at === null && (
                ($l !== null && ! $l->is_half_day)
                || in_array($m?->status, ['absent', 'leave'], true)
                || in_array($weekday, array_map('intval', $offDays), true)
            )) {
                $away[(string) $r->id] = true;
            }
            if ($l?->is_half_day) {
                $half[(string) $r->id] = true;
            }
        }

        return [$away, $half];
    }
}
