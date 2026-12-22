<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\LeaveRequest;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Services\Hr\AttendancePay;
use App\Services\Hr\StaffExpenseTotals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class HrReportController extends Controller
{
    /**
     * Rider performance leaderboard for a date range.
     *
     * Per rider (position = 'rider', active):
     *   earnings = delivered parcels (approved daily_collections.delivery_count) × rate
     *   net      = earnings − approved expenses − rider salary
     *
     * `expenses` is what has been approved and is what net takes off.
     * `expenses_pending` is claimed and still undecided: it is shown and not
     * taken off, and `net_after_pending` says where net lands if all of it is
     * approved. See StaffExpenseTotals for what counts as which.
     *
     * `rate` defaults to 100/parcel; salary is matched by pay period overlap
     * with the range (month string as a legacy fallback). Rows ranked by net
     * descending.
     */
    public function riderPerformance(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'rate' => 'nullable|numeric|min:0',
        ]);

        // Defaulted on the company's clock: at a month boundary the server's
        // date is still last month here for the first hours of the day, and
        // the report would quietly cover the wrong one.
        $hereToday = app('currentCompany')->today();
        $start = $validated['start_date'] ?? $hereToday->copy()->startOfMonth()->toDateString();
        $end = $validated['end_date'] ?? $hereToday->copy()->endOfMonth()->toDateString();
        // Explicit ?rate wins; otherwise fall back to the company's saved default.
        $companyRate = optional(Company::find($companyId))->rider_parcel_rate;
        $rate = (float) ($validated['rate'] ?? $companyRate ?? 100);

        $riders = Staff::where('company_id', $companyId)
            ->where('position', 'rider')
            ->where('is_active', true)
            ->get(['id', 'name']);

        // Delivered parcels — only approved collections represent real deliveries.
        $delivered = DB::table('daily_collections')
            ->where('company_id', $companyId)
            ->where('status', 'approved')
            ->whereBetween('date', [$start, $end])
            ->select('staff_id', DB::raw('SUM(delivery_count) as delivered'))
            ->groupBy('staff_id')
            ->pluck('delivered', 'staff_id');

        $expenses = app(StaffExpenseTotals::class)->between($companyId, $start, $end);

        // Rider salary — non-cancelled runs whose pay PERIOD overlaps the range.
        // Matching only the "YYYY-MM" month string missed (or misdated) any
        // salary whose period straddles into the window but whose month label
        // differs, so an edited/period-based run wouldn't show. Falls back to
        // the legacy `month` field for rows without a period. Mirrors the salary
        // ledger board's matching below.
        $startMonth = substr($start, 0, 7);
        $endMonth = substr($end, 0, 7);
        $salaries = DB::table('salary_payments')
            ->where('company_id', $companyId)
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) use ($start, $end, $startMonth, $endMonth) {
                $q->where(function ($q2) use ($start, $end) {
                    $q2->whereNotNull('period_start')
                        ->where('period_start', '<=', $end)
                        ->where('period_end', '>=', $start);
                })->orWhere(function ($q2) use ($startMonth, $endMonth) {
                    $q2->whereNull('period_start')
                        ->whereBetween('month', [$startMonth, $endMonth]);
                });
            })
            ->select('staff_id', DB::raw('SUM(net_amount) as total'))
            ->groupBy('staff_id')
            ->pluck('total', 'staff_id');

        $rows = $riders->map(function ($r) use ($delivered, $expenses, $salaries, $rate) {
            $d = (int) ($delivered[$r->id] ?? 0);
            $earn = round($d * $rate, 2);
            $exp = $expenses[$r->id]['approved'] ?? 0.0;
            $expPending = $expenses[$r->id]['pending'] ?? 0.0;
            $sal = round((float) ($salaries[$r->id] ?? 0), 2);

            return [
                'staff_id' => $r->id,
                'name' => $r->name,
                'delivered' => $d,
                'earnings' => $earn,
                'expenses' => $exp,
                'expenses_pending' => $expPending,
                'salary' => $sal,
                'net' => round($earn - $exp - $sal, 2),
                'net_after_pending' => round($earn - $exp - $expPending - $sal, 2),
            ];
        })->sortByDesc('net')->values();

        return response()->json([
            'data' => $rows,
            'rate' => $rate,
            'start_date' => $start,
            'end_date' => $end,
            'totals' => [
                'delivered' => (int) $rows->sum('delivered'),
                'earnings' => round($rows->sum('earnings'), 2),
                'expenses' => round($rows->sum('expenses'), 2),
                'expenses_pending' => round($rows->sum('expenses_pending'), 2),
                'salary' => round($rows->sum('salary'), 2),
                'net' => round($rows->sum('net'), 2),
                'net_after_pending' => round($rows->sum('net_after_pending'), 2),
            ],
        ]);
    }

    /**
     * HR overview tiles for the dashboard.
     * { headcount, active, riders, on_leave_today, present_today, pending_leaves, payroll_month_total }
     */
    public function overview(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        /*
         | "Today" on this dashboard is the company's today.
         |
         | `date` on an attendance row is a local calendar day, and
         | config('app.timezone') is UTC while a company defaults to
         | Asia/Kathmandu — so for the first five and three quarter hours of
         | each Nepali day this showed yesterday's present/absent counts under
         | today's heading. Couriers start before six.
         */
        $hereToday = app('currentCompany')->today();
        $today = $hereToday->toDateString();
        $month = $hereToday->format('Y-m');

        // Deactivated staff are excluded everywhere on the HR dashboard, so
        // scope the base query to active members. Headcount therefore reflects
        // the current active workforce, not everyone ever hired.
        $staff = Staff::where('company_id', $companyId)->where('is_active', true);
        $headcount = (clone $staff)->count();
        $active = $headcount;
        $riders = (clone $staff)->where('position', 'rider')->count();

        $todayAttendance = Attendance::where('company_id', $companyId)->whereDateOn('date', $today)->get();
        $presentToday = $todayAttendance->where('status', 'present')->count();
        $halfDayToday = $todayAttendance->where('status', 'half_day')->count();
        $onLeaveToday = $todayAttendance->whereIn('status', ['leave', 'half_day'])->count();
        $absentToday = $todayAttendance->where('status', 'absent')->count();

        $pendingLeaves = LeaveRequest::where('company_id', $companyId)
            ->where('status', 'pending')
            ->count();

        $payrollMonth = SalaryPayment::where('company_id', $companyId)
            ->where('month', $month)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(net_amount), 0) as total, COALESCE(SUM(CASE WHEN status = ? THEN net_amount ELSE 0 END), 0) as paid', ['paid'])
            ->first();

        return response()->json([
            'headcount' => $headcount,
            'active' => $active,
            'riders' => $riders,
            'today' => [
                'date' => $today,
                'present' => $presentToday,
                'half_day' => $halfDayToday,
                'on_leave' => $onLeaveToday,
                'absent' => $absentToday,
                'unmarked' => max(0, $active - $todayAttendance->count()),
            ],
            'pending_leaves' => $pendingLeaves,
            'payroll' => [
                'month' => $month,
                'count' => (int) ($payrollMonth->cnt ?? 0),
                'total' => (float) ($payrollMonth->total ?? 0),
                'paid' => (float) ($payrollMonth->paid ?? 0),
            ],
        ]);
    }

    /**
     * Leave breakdown for a month: counts by leave_type and status, plus per-staff totals.
     */
    public function leaveSummary(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m', 'required_without_all:start_date,end_date'],
            'start_date' => ['nullable', 'date_format:Y-m-d', 'required_with:end_date'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'required_with:start_date', 'after_or_equal:start_date'],
        ]);

        if (! empty($validated['start_date'])) {
            $start = Carbon::parse($validated['start_date'])->startOfDay();
            $end = Carbon::parse($validated['end_date'])->startOfDay();
        } else {
            [$year, $month] = explode('-', $validated['month']);
            $start = Carbon::createFromDate((int) $year, (int) $month, 1)->startOfMonth();
            $end = (clone $start)->endOfMonth();
        }

        $rows = LeaveRequest::with('staff:id,name')
            ->where('company_id', $companyId)
            ->where(function ($q) use ($start, $end) {
                // A leave request counts if its range overlaps the window.
                $q->where('start_date', '<=', $end->toDateString())
                    ->where('end_date', '>=', $start->toDateString());
            })
            ->get();

        $byType = [];
        $byStatus = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        $perStaff = [];
        foreach ($rows as $r) {
            $byType[$r->leave_type] = ($byType[$r->leave_type] ?? 0) + 1;
            $byStatus[$r->status] = ($byStatus[$r->status] ?? 0) + 1;
            $key = $r->staff_id;
            if (! isset($perStaff[$key])) {
                $perStaff[$key] = [
                    'staff_id' => $r->staff_id,
                    'staff_name' => $r->staff?->name,
                    'count' => 0,
                    'days' => 0,
                ];
            }
            $perStaff[$key]['count']++;
            $perStaff[$key]['days'] += (float) ($r->days_count > 0 ? $r->days_count : ($r->is_half_day ? 0.5 : (Carbon::parse($r->start_date)->diffInDays(Carbon::parse($r->end_date)) + 1)));
        }

        return response()->json([
            'month' => $validated['month'] ?? $start->format('Y-m'),
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'total' => $rows->count(),
            'by_type' => $byType,
            'by_status' => $byStatus,
            'per_staff' => array_values($perStaff),
        ]);
    }

    /**
     * Payroll vs attendance for a month: shows attendance-derived payable side-by-side
     * with the actual SalaryPayment net_amount.
     */
    public function payrollVsAttendance(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m', 'required_without_all:start_date,end_date'],
            'start_date' => ['nullable', 'date_format:Y-m-d', 'required_with:end_date'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'required_with:start_date', 'after_or_equal:start_date'],
        ]);

        if (! empty($validated['start_date'])) {
            $start = Carbon::parse($validated['start_date'])->startOfDay();
            $end = Carbon::parse($validated['end_date'])->startOfDay();
        } else {
            [$year, $month] = explode('-', $validated['month']);
            $start = Carbon::createFromDate((int) $year, (int) $month, 1)->startOfMonth();
            $end = (clone $start)->endOfMonth();
        }

        $rangeDays = (int) $start->diffInDays($end->copy()->startOfDay()) + 1;

        $staff = Staff::where('company_id', $companyId)->where('is_active', true)
            ->orderBy('name')->get(['id', 'name', 'salary', 'join_date', 'left_on',
                'requires_office_checkin', 'weekly_off_days']);

        $company = Company::findOrFail($companyId);
        $attendance = Attendance::where('company_id', $companyId)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy('staff_id');

        // A SalaryPayment counts when its period overlaps the window. Falls
        // back to the legacy `month` field for rows that pre-date the
        // period_start/period_end columns.
        $salaries = SalaryPayment::where('company_id', $companyId)
            ->where(function ($q) use ($start, $end) {
                $q->where(function ($q2) use ($start, $end) {
                    $q2->whereNotNull('period_start')
                        ->where('period_start', '<=', $end->toDateString())
                        ->where('period_end', '>=', $start->toDateString());
                })->orWhere(function ($q2) use ($start, $end) {
                    $q2->whereNull('period_start')
                        ->where('month', '>=', $start->format('Y-m'))
                        ->where('month', '<=', $end->format('Y-m'));
                });
            })
            ->get()
            ->keyBy('staff_id');

        $rows = [];
        $totals = [
            'attendance_payable' => 0,
            'salary_net' => 0,
            'paid' => 0,
        ];
        foreach ($staff as $s) {
            $records = $attendance->get($s->id, collect());
            $pay = AttendancePay::for($company, $s, $records, $start, $end);
            $payable = $pay['payable'];

            $sal = $salaries->get($s->id);
            $rows[] = [
                'staff_id' => $s->id,
                'staff_name' => $s->name,
                'base_salary' => (float) $s->salary,
                'paid_factor' => $pay['paid_days'],
                'attendance_payable' => $payable,
                'salary_net' => $sal ? (float) $sal->net_amount : null,
                'salary_status' => $sal?->status,
                'variance' => $sal ? round(((float) $sal->net_amount) - $payable, 2) : null,
            ];
            $totals['attendance_payable'] += $payable;
            $totals['salary_net'] += $sal ? (float) $sal->net_amount : 0;
            $totals['paid'] += ($sal && $sal->status === 'paid') ? (float) $sal->net_amount : 0;
        }

        return response()->json([
            'month' => $validated['month'] ?? $start->format('Y-m'),
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'days_in_range' => $rangeDays,
            'totals' => $totals,
            'rows' => $rows,
        ]);
    }
}
