<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\LeaveRequest;
use App\Models\Staff;
use App\Services\Hr\AttendancePay;
use App\Services\Hr\InactiveStaffAttendance;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceController extends Controller
{
    /**
     * Admin — list attendance for a company.
     * Filters: from, to, staff_id, status, per_page (or all=1 to bypass pagination).
     */
    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'staff_id' => ['nullable', 'string'],
            'status' => ['nullable', 'in:present,absent,half_day,leave,holiday,weekend'],
            'per_page' => ['nullable', 'integer', 'between:1,500'],
            'all' => ['nullable', 'boolean'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        $query = Attendance::with(['staff:id,name,position'])
            ->where('company_id', $companyId);

        // With the company setting on, inactive staff and riders drop out of
        // the list. Asking for one named person still shows them, so their
        // own history stays reachable.
        if (empty($validated['staff_id']) && empty($validated['include_inactive'])
            && InactiveStaffAttendance::enabledFor($companyId)) {
            InactiveStaffAttendance::onlyActiveStaff($query, $companyId);
        }

        if (! empty($validated['from'])) {
            $query->whereDateFrom('date', $validated['from']);
        }
        if (! empty($validated['to'])) {
            $query->whereDateUpTo('date', $validated['to']);
        }
        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $query->orderBy('date', 'desc')->orderBy('staff_id');

        if (! empty($validated['all'])) {
            return response()->json(['data' => $query->limit(5000)->get()]);
        }

        return response()->json($query->paginate((int) ($validated['per_page'] ?? 50)));
    }

    /**
     * Admin — bulk upsert attendance for a single date.
     * Payload: { date: "YYYY-MM-DD", entries: [ { staff_id, status, half_day_period?, check_in?, check_out?, hours?, notes? } ] }
     */
    public function bulkUpsert(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Some browsers serialise <input type="time"> as "HH:mm:ss" and the
        // empty input as "" — both used to fail date_format:H:i. Normalise
        // every time + free-text field before validation.
        $entries = $request->input('entries', []);
        if (is_array($entries)) {
            foreach ($entries as $i => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                foreach (['check_in', 'check_out'] as $tf) {
                    $val = $entry[$tf] ?? null;
                    if ($val === '' || $val === null) {
                        $entries[$i][$tf] = null;

                        continue;
                    }
                    if (is_string($val) && preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $val, $m)) {
                        $entries[$i][$tf] = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
                    }
                }
                foreach (['notes', 'half_day_period'] as $sf) {
                    if (isset($entry[$sf]) && $entry[$sf] === '') {
                        $entries[$i][$sf] = null;
                    }
                }
                if (isset($entry['hours']) && $entry['hours'] === '') {
                    $entries[$i]['hours'] = null;
                }
            }
            $request->merge(['entries' => $entries]);
        }

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'entries' => ['required', 'array', 'min:1'],
            /*
             * This company's staff, and only its own.
             *
             * `exists:staff,id` accepts any id in the table, so an id belonging
             * to another company validated cleanly and the row was then written
             * with this company_id and that staff_id — a record in one set of
             * books pointing at somebody else's employee, whose name the
             * attendance list would then display.
             */
            'entries.*.staff_id' => [
                'required', 'string',
                Rule::exists('staff', 'id')->where('company_id', $companyId),
            ],
            'entries.*.status' => ['required', 'in:present,absent,half_day,leave,holiday,weekend'],
            'entries.*.half_day_period' => ['nullable', 'in:first_half,second_half'],
            'entries.*.check_in' => ['nullable', 'date_format:H:i'],
            'entries.*.check_out' => ['nullable', 'date_format:H:i'],
            'entries.*.hours' => ['nullable', 'numeric', 'between:0,24'],
            'entries.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        /*
         * Nobody who has left is marked present.
         *
         * Deactivating a staff member takes them off the attendance sheet — the
         * screen stops listing them and the summary stops counting them. The
         * endpoint did neither, so a stale page, a queued request or a direct
         * call still wrote rows for somebody who had gone; rows the summary then
         * hid, which is the worst of both — recorded, and invisible.
         */
        $inactive = Staff::where('company_id', $companyId)
            ->whereIn('id', array_column($data['entries'], 'staff_id'))
            ->where('is_active', false)
            ->pluck('name', 'id');

        if ($inactive->isNotEmpty()) {
            return response()->json([
                'message' => 'These staff are inactive and cannot be marked: '
                    .$inactive->values()->implode(', ').'. Reactivate them first if this is wrong.',
                'inactive_staff_ids' => $inactive->keys()->all(),
            ], 422);
        }

        /*
         * And nobody is marked for a day after their last one.
         *
         * The same guard as above, for the leaving date rather than the active
         * switch — and it has to be the date being marked, not today, because
         * that is the whole reason the leaving date exists. A rider who left on
         * the 20th can still have the 18th filled in; the 21st is not theirs to
         * have.
         */
        $departed = Staff::where('company_id', $companyId)
            ->whereIn('id', array_column($data['entries'], 'staff_id'))
            ->whereNotNull('left_on')
            ->where('left_on', '<', $data['date'])
            ->pluck('name', 'id');

        if ($departed->isNotEmpty()) {
            return response()->json([
                'message' => 'These staff had already left on '.$data['date'].', so they cannot be '
                    .'marked for it: '.$departed->values()->implode(', ')
                    .'. Clear or correct the leaving date on Staff & Riders if this is wrong.',
                'departed_staff_ids' => $departed->keys()->all(),
            ], 422);
        }

        $canOverrideLock = $user->hasFeatureAccess($companyId, 'attendance', 'approve');

        // Once an attendance row is saved for a (staff, date), only an approver
        // (super_admin / company_admin / hr_manager) may overwrite it. Anyone
        // else must go through the change-request flow.
        if (! $canOverrideLock) {
            $staffIds = array_column($data['entries'], 'staff_id');
            $lockedStaffIds = Attendance::where('company_id', $companyId)
                ->where('date', $data['date'])
                ->whereIn('staff_id', $staffIds)
                ->pluck('staff_id')
                ->all();

            if (! empty($lockedStaffIds)) {
                return response()->json([
                    'message' => 'Attendance for one or more staff on '.$data['date'].' is already saved and locked. Submit a change request for admin approval.',
                    'locked_staff_ids' => $lockedStaffIds,
                ], 423);
            }
        }

        $saved = [];
        DB::transaction(function () use ($data, $companyId, $user, &$saved) {
            foreach ($data['entries'] as $entry) {
                $paidFactor = self::paidFactorFor($entry['status'] ?? 'present');
                $row = Attendance::where('company_id', $companyId)
                    ->where('staff_id', $entry['staff_id'])
                    ->whereDateOn('date', $data['date'])
                    ->first() ?? new Attendance([
                        'company_id' => $companyId,
                        'staff_id' => $entry['staff_id'],
                        'date' => $data['date'],
                    ]);
                $row->fill([
                    'status' => $entry['status'],
                    'half_day_period' => $entry['status'] === 'half_day' ? ($entry['half_day_period'] ?? 'first_half') : null,
                    'check_in' => $entry['check_in'] ?? null,
                    'check_out' => $entry['check_out'] ?? null,
                    'hours' => $entry['hours'] ?? null,
                    'paid_factor' => $paidFactor,
                    'notes' => $entry['notes'] ?? null,
                    'marked_by' => $user->id,
                ])->save();
                $saved[] = $row;
            }
        });

        return response()->json(['saved' => count($saved), 'data' => $saved]);
    }

    /**
     * Admin — single update.
     */
    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $row = Attendance::where('company_id', $companyId)->findOrFail($id);

        // Saved attendance is locked for non-approvers — they must submit a
        // change request that an admin reviews.
        if (! $user->hasFeatureAccess($companyId, 'attendance', 'approve')) {
            return response()->json([
                'message' => 'Attendance is locked once saved. Submit a change request for admin approval.',
            ], 423);
        }

        $payload = $request->all();
        foreach (['check_in', 'check_out'] as $tf) {
            if (! array_key_exists($tf, $payload)) {
                continue;
            }
            $val = $payload[$tf];
            if ($val === '' || $val === null) {
                $payload[$tf] = null;
            } elseif (is_string($val) && preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $val, $m)) {
                $payload[$tf] = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
            }
        }
        if (isset($payload['hours']) && $payload['hours'] === '') {
            $payload['hours'] = null;
        }
        if (isset($payload['notes']) && $payload['notes'] === '') {
            $payload['notes'] = null;
        }
        $request->merge($payload);

        $data = $request->validate([
            'status' => ['nullable', 'in:present,absent,half_day,leave,holiday,weekend'],
            'half_day_period' => ['nullable', 'in:first_half,second_half'],
            'check_in' => ['nullable', 'date_format:H:i'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'hours' => ['nullable', 'numeric', 'between:0,24'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if (isset($data['status'])) {
            $data['paid_factor'] = self::paidFactorFor($data['status']);
            if ($data['status'] !== 'half_day') {
                $data['half_day_period'] = null;
            }
        }
        $row->update($data);

        return response()->json($row->fresh(['staff:id,name']));
    }

    /**
     * Approver — decide one day's overtime. Approving fewer minutes than were
     * worked is allowed; approving more is not.
     */
    public function reviewOvertime(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $row = Attendance::where('company_id', $companyId)->findOrFail($id);
        if ($row->overtime_minutes <= 0) {
            return response()->json(['message' => 'There is no overtime on this day.'], 422);
        }

        $data = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:'.$row->overtime_minutes],
        ]);

        $approved = $data['action'] === 'approve';
        $row->forceFill([
            'overtime_status' => $approved ? 'approved' : 'rejected',
            'overtime_approved_minutes' => $approved ? ($data['minutes'] ?? $row->overtime_minutes) : 0,
            'overtime_reviewed_by' => $user->id,
            'overtime_reviewed_at' => now(),
        ])->save();

        return response()->json($row->fresh(['staff:id,name']));
    }

    /**
     * Admin — destroy a single attendance record.
     */
    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $row = Attendance::where('company_id', $companyId)->findOrFail($id);
        $row->deletionReason = $request->input('reason');
        $row->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Admin — monthly summary per staff for a YYYY-MM.
     * Returns: [{ staff_id, staff_name, present, absent, half_day, leave, holiday, paid_days }]
     */
    public function summary(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            // Either pass `month=YYYY-MM` (legacy) or explicit `start_date`/`end_date`.
            'month' => ['nullable', 'date_format:Y-m', 'required_without_all:start_date,end_date'],
            'start_date' => ['nullable', 'date_format:Y-m-d', 'required_with:end_date'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'required_with:start_date', 'after_or_equal:start_date'],
            'staff_id' => ['nullable', 'string'],
        ]);

        if (! empty($validated['start_date'])) {
            $start = Carbon::parse($validated['start_date'])->startOfDay();
            $end = Carbon::parse($validated['end_date'])->startOfDay();
        } else {
            [$year, $month] = explode('-', $validated['month']);
            $start = Carbon::createFromDate((int) $year, (int) $month, 1)->startOfMonth();
            $end = (clone $start)->endOfMonth();
        }

        // Inclusive day count for the selected window — used as the working-day
        // denominator so per-day rate scales with the range the user picked.
        $rangeDays = (int) $start->diffInDays($end->copy()->startOfDay()) + 1;

        $query = Attendance::where('company_id', $companyId)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()]);
        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        $rows = $query->get();
        $byStaff = $rows->groupBy('staff_id');

        // The company's day, not the server's. A leaving date is a local
        // calendar day, so asking UTC what today is marks somebody departed
        // early for the first few hours of every Nepali morning.
        $todayHere = app('currentCompany')->today()->toDateString();

        /*
         * Everybody still here, plus anybody who has left but worked in this
         * period.
         *
         * Active-only was dropping history on the floor: the rows above were
         * already fetched, and somebody who left in March simply vanished from
         * March — a month they were paid for. A person leaving cannot change
         * what they did while they were here, and an attendance summary that
         * quietly rewrites a past month is worse than one that shows a name
         * nobody recognises.
         *
         * They stay off the marking sheet, which is a different list; this is
         * the record, and the record keeps them.
         */
        $workedHere = $rows->pluck('staff_id')->unique()->filter()->all();

        $staffMap = Staff::where('company_id', $companyId)
            ->when(! empty($validated['staff_id']), fn ($q) => $q->where('id', $validated['staff_id']))
            // Still here during this window, or gone but with rows in it. A
            // leaver with a date is off the windows that start after their last
            // day, so October stops listing somebody who left in August — while
            // August keeps them, because the clause below keeps anybody the
            // records name.
            ->where(fn ($q) => $q->where(
                fn ($still) => $still->where('is_active', true)
                    ->workingOn($start->toDateString())
            )->orWhereIn('id', $workedHere))
            ->orderBy('name')
            ->get(['id', 'name', 'position', 'salary', 'is_active', 'join_date', 'left_on',
                'requires_office_checkin', 'weekly_off_days'])
            ->keyBy('id');

        $company = Company::findOrFail($companyId);
        $result = [];
        foreach ($staffMap as $staff) {
            $records = $byStaff->get($staff->id, collect());
            $counts = [
                'present' => $records->where('status', 'present')->count(),
                'absent' => $records->where('status', 'absent')->count(),
                'half_day' => $records->where('status', 'half_day')->count(),
                'leave' => $records->where('status', 'leave')->count(),
                'holiday' => $records->where('status', 'holiday')->count(),
                'weekend' => $records->where('status', 'weekend')->count(),
            ];
            $pay = AttendancePay::for($company, $staff, $records, $start, $end);
            $result[] = [
                'staff_id' => $staff->id,
                'staff_name' => $staff->name,
                'position' => $staff->position,
                // So the screen can say why somebody with a full month of
                // attendance is no longer on the marking sheet. Either reason
                // counts: the switch is off, or their last working day has
                // passed — and the second is now the usual one, because it is
                // the one that does not also stop a final salary payment.
                'has_left' => ! $staff->is_active || $staff->hadLeftBy($todayHere),
                'left_on' => $staff->left_on?->toDateString(),
                'base_salary' => (float) $staff->salary,
                'working_days' => $pay['working_days'],
                'per_day_rate' => $pay['per_day_rate'],
                'paid_days' => $pay['paid_days'],
                'days_off' => $pay['days_off'],
                'unpaid_days' => $pay['unpaid_days'],
                'attendance_payable' => $pay['payable'],
                'absence_fine' => $pay['fine'],
                'counts' => $counts,
                'late_days' => $records->where('late_minutes', '>', 0)->count(),
                'late_minutes' => (int) $records->sum('late_minutes'),
                'overtime_pending_minutes' => (int) $records->where('overtime_status', 'pending')->sum('overtime_minutes'),
                'overtime_approved_minutes' => (int) $records->sum('overtime_approved_minutes'),
            ];
        }

        return response()->json([
            'month' => $validated['month'] ?? $start->format('Y-m'),
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'days_in_month' => $start->daysInMonth,
            'days_in_range' => $rangeDays,
            'rows' => $result,
        ]);
    }

    /**
     * Rider — own attendance.
     */
    public function riderIndex(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $query = Attendance::where('staff_id', $staff->id);
        if (! empty($validated['from'])) {
            $query->whereDateFrom('date', $validated['from']);
        }
        if (! empty($validated['to'])) {
            $query->whereDateUpTo('date', $validated['to']);
        }

        return response()->json($query->orderBy('date', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 50)));
    }

    /**
     * Sync approved leave requests into attendance rows for the requested span.
     * Idempotent — overwrites existing attendance rows for those dates.
     */
    public static function syncFromLeave(LeaveRequest $leave): void
    {
        if ($leave->status !== 'approved') {
            return;
        }

        $period = CarbonPeriod::create($leave->start_date, $leave->end_date);
        foreach ($period as $day) {
            $isHalf = $leave->is_half_day && $leave->start_date->equalTo($leave->end_date);
            $status = $isHalf ? 'half_day' : 'leave';
            $paidFactor = $isHalf ? 0.5 : self::paidFactorFor('leave');

            $row = Attendance::where('company_id', $leave->company_id)
                ->where('staff_id', $leave->staff_id)
                ->whereDateOn('date', $day->toDateString())
                ->first() ?? new Attendance([
                    'company_id' => $leave->company_id,
                    'staff_id' => $leave->staff_id,
                    'date' => $day->toDateString(),
                ]);
            $row->fill([
                'status' => $status,
                'half_day_period' => $isHalf ? $leave->half_day_period : null,
                'paid_factor' => $paidFactor,
                'leave_request_id' => $leave->id,
                'notes' => 'Auto-synced from leave request',
                'marked_by' => $leave->reviewed_by,
            ])->save();
        }
    }

    /**
     * Map status -> default paid_factor.
     * Approved leaves are paid by default; half-day = 0.5; absent/weekend = 0; holiday = 1.
     */
    public static function paidFactorFor(string $status): float
    {
        return match ($status) {
            'present', 'leave', 'holiday' => 1.0,
            'half_day' => 0.5,
            'absent', 'weekend' => 0.0,
            default => 0.0,
        };
    }
}
