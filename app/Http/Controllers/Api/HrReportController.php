<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\LeaveRequest;
use App\Models\SalaryPayment;
use App\Models\Staff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class HrReportController extends Controller
{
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

        $today = Carbon::today()->toDateString();
        $month = Carbon::today()->format('Y-m');

        // Deactivated staff are excluded everywhere on the HR dashboard, so
        // scope the base query to active members. Headcount therefore reflects
        // the current active workforce, not everyone ever hired.
        $staff = Staff::where('company_id', $companyId)->where('is_active', true);
        $headcount = (clone $staff)->count();
        $active = $headcount;
        $riders = (clone $staff)->where('position', 'rider')->count();

        $todayAttendance = Attendance::where('company_id', $companyId)->whereDate('date', $today)->get();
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

        $rangeDays = $start->diffInDays($end) + 1;

        $staff = Staff::where('company_id', $companyId)->where('is_active', true)
            ->orderBy('name')->get(['id', 'name', 'salary']);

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
            $paidFactor = (float) $records->sum('paid_factor');
            $workingDays = $rangeDays;
            $perDay = $workingDays > 0 ? round(((float) $s->salary) / $workingDays, 2) : 0;
            $payable = round($paidFactor * $perDay, 2);

            $sal = $salaries->get($s->id);
            $rows[] = [
                'staff_id' => $s->id,
                'staff_name' => $s->name,
                'base_salary' => (float) $s->salary,
                'paid_factor' => $paidFactor,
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
