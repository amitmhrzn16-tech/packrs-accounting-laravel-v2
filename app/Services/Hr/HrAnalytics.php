<?php

namespace App\Services\Hr;

use App\Models\Attendance;
use App\Models\BiometricUser;
use App\Models\Company;
use App\Models\DailyCollection;
use App\Models\HrOnboardingLink;
use App\Models\LeaveRequest;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\StaffForm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The staff figures month by month, for the HR Analytics page.
 *
 * Counts and totals only. The one place a person is named is the list of
 * riders by parcels, which the HR reports already show to the same grant.
 *
 * What the records cannot say is said in `gaps` and not guessed: somebody with
 * no joining date counts as here from the start, and somebody made inactive
 * with no last day is left out of the past.
 */
class HrAnalytics
{
    private const WORKED = ['present' => 1.0, 'half_day' => 0.5, 'leave' => 0.0, 'absent' => 0.0];

    public function __construct(private readonly OnboardingSystem $onboarding) {}

    public function for(Company $company, int $months, bool $maySeePay): array
    {
        $today = $company->today();
        $from = $today->copy()->startOfMonth()->subMonthsNoOverflow($months - 1);
        $keys = collect(range(0, $months - 1))->map(fn ($i) => $from->copy()->addMonthsNoOverflow($i)->format('Y-m'));

        $staff = Staff::where('company_id', $company->id)
            ->get(['id', 'name', 'position', 'is_active', 'join_date', 'left_on']);
        // The same people the HR dashboard counts, so the two pages agree.
        $active = $staff->where('is_active', true);

        return [
            'as_of' => $today->toDateString(),
            'from' => $from->toDateString(),
            'months' => $keys,
            'people' => $this->people($staff, $active, $keys, $today),
            'attendance' => $this->attendance($company, $from, $today, $keys),
            'leave' => $this->leave($company, $from, $today),
            'riders' => $this->riders($company, $staff, $from, $today, $keys),
            'pay' => $maySeePay ? $this->pay($company, $keys) : null,
            'hiring' => $this->hiring($company),
            'gaps' => $this->gaps($company, $staff, $active, $today, $maySeePay),
        ];
    }

    private function people(Collection $staff, Collection $active, Collection $keys, Carbon $today): array
    {
        $byMonth = $keys->map(function (string $key) use ($staff, $today) {
            $start = $key.'-01';
            $end = min(Carbon::parse($start)->endOfMonth()->toDateString(), $today->toDateString());
            $joined = fn (Staff $s) => $s->join_date?->toDateString();
            $left = fn (Staff $s) => $s->left_on?->toDateString();

            return [
                'month' => $key,
                'headcount' => $staff->filter(fn (Staff $s) => ($s->is_active || $left($s) !== null)
                    && ($joined($s) === null || $joined($s) <= $end)
                    && ($left($s) === null || $left($s) > $end))->count(),
                'joined' => $staff->filter(fn (Staff $s) => $joined($s) >= $start && $joined($s) <= $end)->count(),
                'left' => $staff->filter(fn (Staff $s) => $left($s) >= $start && $left($s) <= $end)->count(),
            ];
        });

        $bands = ['Under 3 months' => 3, '3 to 6 months' => 6, '6 to 12 months' => 12, '1 to 2 years' => 24, 'Over 2 years' => INF];
        $time = array_fill_keys(array_keys($bands), 0);
        foreach ($active as $s) {
            if ($s->join_date === null || $s->join_date->gt($today)) {
                continue;
            }
            $monthsHere = $s->join_date->diffInMonths($today);
            foreach ($bands as $label => $upTo) {
                if ($monthsHere < $upTo) {
                    $time[$label]++;
                    break;
                }
            }
        }

        $positions = $active->groupBy(fn (Staff $s) => mb_strtolower(trim((string) $s->position)) ?: 'not set')
            ->map(fn (Collection $g, string $name) => ['name' => mb_convert_case($name, MB_CASE_TITLE), 'count' => $g->count()])
            ->sortByDesc('count')->values();

        return [
            'active' => $active->count(),
            'riders' => $active->filter(fn (Staff $s) => $this->isRider($s))->count(),
            'by_month' => $byMonth,
            'positions' => $positions->count() <= 8 ? $positions
                : $positions->take(7)->push(['name' => 'Others', 'count' => $positions->slice(7)->sum('count')]),
            'time_here' => collect($time)->map(fn ($n, $label) => ['name' => $label, 'count' => $n])->values(),
        ];
    }

    private function attendance(Company $company, Carbon $from, Carbon $today, Collection $keys): array
    {
        $rows = Attendance::where('company_id', $company->id)
            ->whereDateFrom('date', $from->toDateString())->whereDateUpTo('date', $today->toDateString())
            ->whereIn('status', array_keys(self::WORKED))
            ->toBase()
            ->selectRaw('SUBSTR(date, 1, 10) as on_day, status, COUNT(*) as people,'
                .' SUM(CASE WHEN late_minutes > 0 THEN 1 ELSE 0 END) as late,'
                .' SUM(COALESCE(overtime_approved_minutes, 0)) as overtime')
            ->groupByRaw('SUBSTR(date, 1, 10), status')->get();

        $sum = function (Collection $rows): array {
            $counts = collect(self::WORKED)->map(fn ($_, $status) => (int) $rows->where('status', $status)->sum('people'));
            $all = $counts->sum();
            $worked = $counts->map(fn ($n, $status) => $n * self::WORKED[$status])->sum();

            return [
                ...$counts->all(),
                'rate' => $all ? round($worked / $all * 100, 1) : null,
                'late' => (int) $rows->sum('late'),
                'overtime_hours' => round($rows->sum('overtime') / 60, 1),
            ];
        };
        $byMonth = $rows->groupBy(fn ($r) => substr($r->on_day, 0, 7));
        $byWeekday = $rows->groupBy(fn ($r) => Carbon::parse($r->on_day)->dayOfWeek);

        return [
            'total' => $sum($rows),
            'by_month' => $keys->map(fn ($m) => ['month' => $m] + $sum($byMonth->get($m, collect()))),
            'by_weekday' => collect(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'])
                ->map(fn ($name, $i) => ['day' => $name] + $sum($byWeekday->get($i, collect()))),
        ];
    }

    private function leave(Company $company, Carbon $from, Carbon $today): array
    {
        $approved = LeaveRequest::where('company_id', $company->id)->where('status', 'approved')
            ->whereDateFrom('start_date', $from->toDateString())->whereDateUpTo('start_date', $today->toDateString())
            ->get(['leave_type', 'start_date', 'end_date', 'is_half_day', 'days_count']);

        $days = fn (LeaveRequest $r) => (float) ($r->days_count > 0 ? $r->days_count
            : ($r->is_half_day ? 0.5 : Carbon::parse($r->start_date)->diffInDays(Carbon::parse($r->end_date)) + 1));

        return [
            'waiting' => LeaveRequest::where('company_id', $company->id)->where('status', 'pending')->count(),
            'days' => round($approved->sum($days), 1),
            'by_type' => $approved->groupBy(fn (LeaveRequest $r) => mb_strtolower((string) $r->leave_type))
                ->map(fn (Collection $g, string $type) => [
                    'name' => ucfirst(str_replace('_', ' ', $type)), 'days' => round($g->sum($days), 1),
                ])->sortByDesc('days')->values(),
        ];
    }

    private function riders(Company $company, Collection $staff, Carbon $from, Carbon $today, Collection $keys): array
    {
        // Approved collections only: the same parcels the rider report counts.
        $approved = fn (Carbon $since) => DailyCollection::where('company_id', $company->id)->where('status', 'approved')
            ->whereDateFrom('date', $since->toDateString())->whereDateUpTo('date', $today->toDateString())->toBase();
        $sums = 'SUM(delivery_count) as parcels, SUM(return_count) as returned, COUNT(DISTINCT SUBSTR(date, 1, 10)) as days';

        $byMonth = $approved($from)->selectRaw("SUBSTR(date, 1, 7) as in_month, staff_id, {$sums}")
            ->groupByRaw('SUBSTR(date, 1, 7), staff_id')->get()->groupBy('in_month');

        $since = $today->copy()->subDays(29);
        $names = $staff->pluck('name', 'id');

        return [
            'by_month' => $keys->map(function (string $m) use ($byMonth) {
                $rows = $byMonth->get($m, collect());
                $days = (int) $rows->sum('days');

                return [
                    'month' => $m,
                    'parcels' => (int) $rows->sum('parcels'),
                    'returned' => (int) $rows->sum('returned'),
                    'riders' => $rows->count(),
                    'per_rider_day' => $days ? round($rows->sum('parcels') / $days, 1) : null,
                ];
            }),
            'top_since' => $since->toDateString(),
            'top' => $approved($since)->selectRaw("staff_id, {$sums}")->groupBy('staff_id')->get()
                ->filter(fn ($r) => $r->parcels > 0 && isset($names[$r->staff_id]))
                ->sortByDesc('parcels')->take(10)->map(fn ($r) => [
                    'name' => $names[$r->staff_id], 'parcels' => (int) $r->parcels, 'days' => (int) $r->days,
                    'per_day' => round($r->parcels / max(1, $r->days), 1),
                ])->values(),
        ];
    }

    private function pay(Company $company, Collection $keys): array
    {
        $rows = SalaryPayment::where('company_id', $company->id)->where('status', '!=', 'cancelled')
            ->whereBetween('month', [$keys->first(), $keys->last()])->toBase()
            ->selectRaw("month as in_month, COUNT(DISTINCT staff_id) as people, SUM(net_amount) as total,"
                ." SUM(CASE WHEN status = 'paid' THEN net_amount ELSE 0 END) as paid")
            ->groupBy('month')->get()->keyBy('in_month');

        return ['by_month' => $keys->map(fn (string $m) => [
            'month' => $m,
            'people' => (int) ($rows[$m]->people ?? 0),
            'total' => round((float) ($rows[$m]->total ?? 0), 2),
            'paid' => round((float) ($rows[$m]->paid ?? 0), 2),
        ])];
    }

    private function hiring(Company $company): array
    {
        $link = HrOnboardingLink::for($company->id);
        $summary = $link ? $this->onboarding->summary($link) : null;
        $forms = StaffForm::where('company_id', $company->id)->toBase()
            ->selectRaw('status, COUNT(*) as people')->groupBy('status')->pluck('people', 'status');

        return [
            'connected' => $link !== null,
            'read_at' => $link?->summary_at?->toIso8601String(),
            'error' => $link?->last_error,
            'summary' => $summary,
            'forms' => [
                'waiting' => (int) ($forms[StaffForm::PENDING] ?? 0),
                'approved' => (int) ($forms[StaffForm::APPROVED] ?? 0),
                'rejected' => (int) ($forms[StaffForm::REJECTED] ?? 0),
            ],
        ];
    }

    /** What is missing from the records, and so from the charts. */
    private function gaps(Company $company, Collection $staff, Collection $active, Carbon $today, bool $maySeePay): array
    {
        $month = $today->format('Y-m');
        $fingers = BiometricUser::where('company_id', $company->id);

        $gaps = [
            'no_join_date' => $active->whereNull('join_date')->count(),
            'left_without_a_day' => $staff->where('is_active', false)->whereNull('left_on')->count(),
            'fingerprint_users' => (clone $fingers)->count(),
            'fingerprint_not_linked' => (clone $fingers)->whereNull('staff_id')->count(),
        ];
        if ($maySeePay) {
            $entered = SalaryPayment::where('company_id', $company->id)->where('month', $month)
                ->where('status', '!=', 'cancelled')->distinct()->pluck('staff_id');
            $gaps['no_salary_this_month'] = $active->whereNotIn('id', $entered)->count();
        }

        return $gaps;
    }

    private function isRider(Staff $s): bool
    {
        return mb_strtolower(trim((string) $s->position)) === 'rider';
    }
}
