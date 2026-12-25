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
        $in = $away = [];

        foreach ($riders as $r) {
            $row = [
                'id' => (string) $r->id, 'name' => (string) $r->name,
                'areas' => $r->is_relief_rider ? [] : $r->areas->map(fn ($a) => (string) $a->id)->all(),
            ];
            $l = $leave->get($r->id);
            $m = $marked->get($r->id);
            // Their own days off only. The office being shut does not mean
            // nobody delivers.
            $offDays = is_array($r->weekly_off_days) ? $r->weekly_off_days : [];

            $isAway = $row['id'] === $alsoAway
                || ($m?->checked_in_at === null && (
                    ($l !== null && ! $l->is_half_day)
                    || in_array($m?->status, ['absent', 'leave'], true)
                    || in_array($weekday, array_map('intval', $offDays), true)
                ));

            if ($isAway) {
                $away[] = $row;
            } else {
                $in[] = $row + ['half' => (bool) $l?->is_half_day];
            }
        }

        return new self($in, $away);
    }
}
