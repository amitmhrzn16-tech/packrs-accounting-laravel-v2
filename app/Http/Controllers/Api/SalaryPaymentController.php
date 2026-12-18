<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\AdvanceRecovery;
use App\Models\Attendance;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SalaryPaymentController extends Controller
{
    /**
     * List salary payments with filters and pagination.
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'nullable|string',
            'month' => 'nullable|date_format:Y-m',
            'status' => 'nullable|in:pending,paid,cancelled',
            'search' => 'nullable|string|max:255',
            'include_inactive' => 'nullable|boolean',
            'current_staff_only' => 'nullable|boolean',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = SalaryPayment::where('company_id', $companyId)
            ->with('staff', 'createdByUser');

        /*
         * A payment already made is a fact about money that left the company,
         * and somebody leaving does not undo it.
         *
         * This used to hide every payment belonging to a staff member who had
         * gone, unless the caller thought to ask for them — so a month's salary
         * run stopped adding up the moment anybody resigned, and the figure
         * that went missing was one that had genuinely been paid. The filter is
         * now opt-in the other way round: ask to see only current staff if that
         * is what you want.
         */
        if (! empty($validated['current_staff_only'])) {
            $query->whereHas('staff', function ($q) {
                $q->where('is_active', true);
            });
        }

        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (! empty($validated['month'])) {
            $query->where('month', $validated['month']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->whereHas('staff', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        $perPage = $validated['per_page'] ?? 20;
        $salaryPayments = $query->orderBy('month', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json($salaryPayments);
    }

    /**
     * Create a new salary payment.
     */
    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'required|string|exists:staff,id',
            // `month` is still accepted for backward compatibility, but callers
            // should send `period_start` + `period_end` for explicit ranges.
            'month' => 'nullable|date_format:Y-m',
            'period_start' => 'nullable|date_format:Y-m-d|required_without:month',
            'period_end' => 'nullable|date_format:Y-m-d|required_without:month|after_or_equal:period_start',
            'base_salary' => 'required|numeric|min:0',
            'bonus' => 'nullable|numeric|min:0',
            'deductions' => 'nullable|numeric|min:0',
            'advance_deduction' => 'nullable|numeric|min:0',
            'advance_recoveries' => 'sometimes|array',
            'advance_recoveries.*.advance_id' => 'required_with:advance_recoveries|string|exists:advance_payments,id',
            'advance_recoveries.*.amount' => 'required_with:advance_recoveries|numeric|min:0.01',
            'payment_method' => 'nullable|string|max:100',
            'reference_no' => 'nullable|string|max:100',
            'status' => 'required|in:pending,paid,cancelled',
            'paid_date' => 'nullable|date_format:Y-m-d',
            'bonus_lines' => 'nullable|array',
            'bonus_lines.*.label' => 'required_with:bonus_lines|string|max:100',
            'bonus_lines.*.amount' => 'required_with:bonus_lines|numeric|min:0',
            'deduction_lines' => 'nullable|array',
            'deduction_lines.*.label' => 'required_with:deduction_lines|string|max:100',
            'deduction_lines.*.amount' => 'required_with:deduction_lines|numeric|min:0',
        ]);

        // Nobody who has left is paid again.
        //
        // Refused here and not merely left out of the staff picker, because the
        // picker is a convenience and this is the step that moves money: a
        // stale page or a direct call would otherwise write a payment for
        // somebody who no longer works here.
        $staff = Staff::where('company_id', $companyId)->find($validated['staff_id']);
        if ($staff && ! $staff->is_active) {
            return response()->json([
                'message' => "{$staff->name} is no longer active, so no new salary payment can be "
                    .'raised for them. Their existing payments are still on the list. Reactivate '
                    .'them first if this is wrong.',
                'staff_inactive' => true,
            ], 422);
        }

        // Normalise period + month so we have all three even if the caller only
        // sent one of them. Range overrides month if both arrive.
        if (! empty($validated['period_start'])) {
            $start = Carbon::parse($validated['period_start']);
            $end = Carbon::parse($validated['period_end']);
            $validated['month'] = $start->format('Y-m');
        } else {
            $start = Carbon::parse($validated['month'].'-01')->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $validated['period_start'] = $start->toDateString();
            $validated['period_end'] = $end->toDateString();
        }

        // Reject overlapping periods for the same staff. A new range is a
        // duplicate if any existing entry's period overlaps it
        // (existing.period_start <= new.period_end AND
        //  existing.period_end   >= new.period_start).
        $clash = SalaryPayment::where('company_id', $companyId)
            ->where('staff_id', $validated['staff_id'])
            ->where('status', '!=', 'rejected')
            ->where('period_start', '<=', $end->toDateString())
            ->where('period_end', '>=', $start->toDateString())
            ->with('staff:id,name')
            ->first();

        if ($clash) {
            $staffName = optional($clash->staff)->name ?? 'this staff member';
            $existingRange = optional($clash->period_start)->format('Y-m-d').' → '
                .optional($clash->period_end)->format('Y-m-d');

            return response()->json([
                'message' => "Already paid/generated for {$staffName} for {$existingRange}. Pick a different period.",
                'error_code' => 'SALARY_PERIOD_OVERLAP',
                'conflict' => [
                    'id' => $clash->id,
                    'period_start' => optional($clash->period_start)->toDateString(),
                    'period_end' => optional($clash->period_end)->toDateString(),
                    'status' => $clash->status,
                ],
            ], 422);
        }

        $recoveries = $validated['advance_recoveries'] ?? [];
        unset($validated['advance_recoveries']);

        $recoveryTotal = 0.0;
        foreach ($recoveries as $r) {
            $recoveryTotal += (float) $r['amount'];
        }
        if ($recoveryTotal > 0) {
            $validated['advance_deduction'] = $recoveryTotal;
        }

        $bonus = $validated['bonus'] ?? 0;
        $deductions = $validated['deductions'] ?? 0;
        $advanceDeduction = $validated['advance_deduction'] ?? 0;
        $baseSalary = $validated['base_salary'];

        $netAmount = $baseSalary + $bonus - $deductions - $advanceDeduction;

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;
        $validated['net_amount'] = max(0, $netAmount);

        $salaryPayment = DB::transaction(function () use ($companyId, $validated, $recoveries, $request) {
            $payment = SalaryPayment::create($validated);

            foreach ($recoveries as $r) {
                $advance = AdvancePayment::where('company_id', $companyId)
                    ->lockForUpdate()
                    ->findOrFail($r['advance_id']);
                $principalRemaining = (float) $advance->amount - (float) $advance->recovered_amount;
                $rate = (float) ($advance->interest_rate ?? 0) / 100;
                $totalDueWithInterest = $principalRemaining * (1 + $rate);
                $amount = min((float) $r['amount'], $totalDueWithInterest);
                if ($amount <= 0) {
                    continue;
                }
                AdvanceRecovery::create([
                    'advance_id' => $advance->id,
                    'amount' => $amount,
                    'date' => $validated['paid_date'] ?? now()->toDateString(),
                    'notes' => "Auto-recovered from salary {$validated['month']}",
                    'recovered_by' => $request->user()->id,
                ]);
                $principalApplied = $rate > 0 ? $amount / (1 + $rate) : $amount;
                $advance->recovered_amount = min(
                    (float) $advance->amount,
                    (float) $advance->recovered_amount + $principalApplied
                );
                if ((float) $advance->recovered_amount >= (float) $advance->amount) {
                    $advance->status = 'recovered';
                } elseif ((float) $advance->recovered_amount > 0) {
                    $advance->status = 'partial';
                }
                $advance->save();
            }

            return $payment;
        });

        $salaryPayment->load('staff', 'createdByUser');

        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_SALARIES, 'Salary entry created', [
            'Staff' => optional($salaryPayment->staff)->name,
            'Month' => $salaryPayment->month,
            'Net' => number_format((float) $salaryPayment->net_amount, 2),
            'Advance deduction' => number_format((float) ($salaryPayment->advance_deduction ?? 0), 2),
            'Status' => $salaryPayment->status,
            'Created by' => $request->user()->name ?? $request->user()->email,
        ]);

        return response()->json($salaryPayment, 201);
    }

    /**
     * Get a specific salary payment.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $salaryPayment = SalaryPayment::where('company_id', $companyId)
            ->with('staff', 'createdByUser')
            ->findOrFail($id);

        return response()->json($salaryPayment);
    }

    /**
     * Update a salary payment.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $salaryPayment = SalaryPayment::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'staff_id' => 'sometimes|required|string|exists:staff,id',
            'month' => 'sometimes|required|date_format:Y-m',
            'period_start' => 'sometimes|nullable|date_format:Y-m-d',
            'period_end' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:period_start',
            'base_salary' => 'sometimes|required|numeric|min:0',
            'bonus' => 'sometimes|nullable|numeric|min:0',
            'deductions' => 'sometimes|nullable|numeric|min:0',
            'advance_deduction' => 'sometimes|nullable|numeric|min:0',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'reference_no' => 'sometimes|nullable|string|max:100',
            'status' => 'sometimes|required|in:pending,paid,cancelled',
            'paid_date' => 'sometimes|nullable|date_format:Y-m-d',
            'bonus_lines' => 'sometimes|nullable|array',
            'bonus_lines.*.label' => 'required_with:bonus_lines|string|max:100',
            'bonus_lines.*.amount' => 'required_with:bonus_lines|numeric|min:0',
            'deduction_lines' => 'sometimes|nullable|array',
            'deduction_lines.*.label' => 'required_with:deduction_lines|string|max:100',
            'deduction_lines.*.amount' => 'required_with:deduction_lines|numeric|min:0',
        ]);

        // If the caller is changing the period, run the same overlap guard as
        // on create — but ignore the row being edited.
        $rangeChanging = array_key_exists('period_start', $validated)
            || array_key_exists('period_end', $validated)
            || array_key_exists('month', $validated)
            || array_key_exists('staff_id', $validated);

        if ($rangeChanging) {
            $start = ! empty($validated['period_start'])
                ? Carbon::parse($validated['period_start'])
                : ($salaryPayment->period_start
                    ? Carbon::parse($salaryPayment->period_start)
                    : Carbon::parse(($validated['month'] ?? $salaryPayment->month).'-01')->startOfMonth());
            $end = ! empty($validated['period_end'])
                ? Carbon::parse($validated['period_end'])
                : ($salaryPayment->period_end
                    ? Carbon::parse($salaryPayment->period_end)
                    : $start->copy()->endOfMonth());
            $staffId = $validated['staff_id'] ?? $salaryPayment->staff_id;

            $clash = SalaryPayment::where('company_id', $companyId)
                ->where('staff_id', $staffId)
                ->where('id', '!=', $salaryPayment->id)
                ->where('status', '!=', 'rejected')
                ->where('period_start', '<=', $end->toDateString())
                ->where('period_end', '>=', $start->toDateString())
                ->with('staff:id,name')
                ->first();

            if ($clash) {
                $staffName = optional($clash->staff)->name ?? 'this staff member';
                $existingRange = optional($clash->period_start)->format('Y-m-d').' → '
                    .optional($clash->period_end)->format('Y-m-d');

                return response()->json([
                    'message' => "Already paid/generated for {$staffName} for {$existingRange}. Pick a different period.",
                    'error_code' => 'SALARY_PERIOD_OVERLAP',
                ], 422);
            }

            $validated['period_start'] = $start->toDateString();
            $validated['period_end'] = $end->toDateString();
            if (empty($validated['month'])) {
                $validated['month'] = $start->format('Y-m');
            }
        }

        if (isset($validated['base_salary']) || isset($validated['bonus']) ||
            isset($validated['deductions']) || isset($validated['advance_deduction'])) {
            $baseSalary = $validated['base_salary'] ?? $salaryPayment->base_salary;
            $bonus = $validated['bonus'] ?? $salaryPayment->bonus;
            $deductions = $validated['deductions'] ?? $salaryPayment->deductions;
            $advanceDeduction = $validated['advance_deduction'] ?? $salaryPayment->advance_deduction;

            $validated['net_amount'] = max(0, $baseSalary + $bonus - $deductions - $advanceDeduction);
        }

        $salaryPayment->update($validated);
        $salaryPayment->load('staff', 'createdByUser');

        return response()->json($salaryPayment);
    }

    public function approve(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }
        $entry = SalaryPayment::where('company_id', $companyId)->with('staff')->findOrFail($id);
        $entry->updateQuietly([
            'status' => 'paid',
            // Payroll on the dashboard is summed by paid_date, so a paid entry
            // with no date was absent from the figure it belongs to. Entries
            // raised in bulk carry no date at all. A date already chosen stands.
            'paid_date' => $entry->paid_date ?: now()->toDateString(),
        ]);
        $entry->writeEntryLog('approved');
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_SALARIES, 'Salary approved', [
            'Staff' => optional($entry->staff)->name,
            'Month' => $entry->month,
            'Net' => number_format((float) $entry->net_amount, 2),
            'Approved by' => $request->user()->name ?? $request->user()->email,
        ], '#22c55e');

        return response()->json($entry->fresh());
    }

    /**
     * Pay every salary entry in one request.
     *
     * One request rather than one POST per entry: a courier with sixty riders
     * approving a month's payroll one row at a time is sixty writes against a
     * 60/min limit, and the ones that come back 429 leave the month
     * half-paid — the state nobody chose.
     */
    public function batchApprove(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'required|string',
            'paid_date' => 'nullable|date_format:Y-m-d',
        ]);

        $entries = SalaryPayment::where('company_id', $companyId)
            // Only what is still pending. Approving an entry that is already
            // paid would log a second payment that never happened, and one
            // that was cancelled was cancelled on purpose.
            ->where('status', 'pending')
            ->whereIn('id', $validated['ids'])
            ->with('staff')
            ->get();

        if ($entries->isEmpty()) {
            return response()->json([
                'approved' => 0,
                'skipped' => count($validated['ids']),
                'message' => 'Nothing pending to pay — these entries are already paid or cancelled.',
            ]);
        }

        $netTotal = (float) $entries->sum(fn ($e) => (float) $e->net_amount);
        $paidDate = $validated['paid_date'] ?? now()->toDateString();

        DB::transaction(function () use ($entries, $paidDate) {
            foreach ($entries as $entry) {
                $entry->updateQuietly([
                    'status' => 'paid',
                    // A payment needs a date. Entries raised in bulk carry no
                    // paid_date, and payroll on the dashboard is summed by
                    // paid_date — so marking status alone produced salaries
                    // that were paid and missing from the payroll figure. An
                    // existing date is kept: it is the one somebody chose.
                    'paid_date' => $entry->paid_date ?: $paidDate,
                ]);
                $entry->writeEntryLog('approved');
            }
        });

        // One Slack message for the batch. One per entry would post sixty.
        app(SlackNotifier::class)->notifyForCompanyId(
            $companyId,
            SlackNotifier::MODULE_SALARIES,
            $entries->count().' salary '.($entries->count() === 1 ? 'entry' : 'entries').' paid',
            [
                'Month' => $entries->first()->month,
                'Staff' => $entries->count(),
                'Net total' => number_format($netTotal, 2),
                'Paid on' => $paidDate,
                'Approved by' => $request->user()->name ?? $request->user()->email,
            ],
            '#22c55e',
        );

        return response()->json([
            'approved' => $entries->count(),
            'skipped' => count($validated['ids']) - $entries->count(),
            'net_total' => round($netTotal, 2),
            'paid_date' => $paidDate,
            'ids' => $entries->pluck('id'),
        ]);
    }

    public function reject(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (! $request->user()->canApprove($companyId)) {
            return response()->json(['message' => 'Only admins or accountants can reject entries'], 403);
        }
        $entry = SalaryPayment::where('company_id', $companyId)->with('staff')->findOrFail($id);
        // DB enum is ('pending','paid','cancelled') — writing 'rejected' hits
        // a strict-mode "Data truncated" error and 500s the reject action.
        $entry->updateQuietly(['status' => 'cancelled']);
        $entry->writeEntryLog('rejected', [], $request->input('reason'));
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_SALARIES, 'Salary rejected', [
            'Staff' => optional($entry->staff)->name,
            'Month' => $entry->month,
            'Rejected by' => $request->user()->name ?? $request->user()->email,
        ], '#ef4444');

        return response()->json($entry->fresh());
    }

    /**
     * Get payroll summary aggregated by month.
     */
    public function payrollSummary(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_month' => 'nullable|date_format:Y-m',
            'end_month' => 'nullable|date_format:Y-m|after_or_equal:start_month',
        ]);

        $query = SalaryPayment::where('company_id', $companyId);

        if (! empty($validated['start_month'])) {
            $query->where('month', '>=', $validated['start_month']);
        }

        if (! empty($validated['end_month'])) {
            $query->where('month', '<=', $validated['end_month']);
        }

        $summary = $query->groupBy('month')
            ->select(
                'month',
                DB::raw('COUNT(*) as employee_count'),
                DB::raw('SUM(base_salary) as total_base_salary'),
                DB::raw('SUM(bonus) as total_bonus'),
                DB::raw('SUM(deductions) as total_deductions'),
                DB::raw('SUM(advance_deduction) as total_advance_deduction'),
                DB::raw('SUM(net_amount) as total_net_amount'),
                DB::raw('SUM(CASE WHEN status = "paid" THEN 1 ELSE 0 END) as paid_count'),
                DB::raw('SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) as pending_count')
            )
            ->orderBy('month', 'desc')
            ->get();

        return response()->json($summary);
    }

    /**
     * Attendance-based payable for a single staff for a given month.
     * Used by the Salary creation UI to pre-fill an attendance deduction line.
     *
     * Returns:
     *   {
     *     month, working_days, base_salary, per_day_rate,
     *     paid_factor, paid_days, unpaid_days, attendance_payable,
     *     suggested_deduction, counts: { present, absent, half_day, leave, holiday, weekend }
     *   }
     */
    public function attendancePayable(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => ['required', 'string', 'exists:staff,id'],
            'month' => ['required', 'date_format:Y-m'],
        ]);

        $staff = Staff::where('company_id', $companyId)->findOrFail($validated['staff_id']);

        [$year, $month] = explode('-', $validated['month']);
        $start = Carbon::createFromDate((int) $year, (int) $month, 1)->startOfMonth();
        $end = (clone $start)->endOfMonth();

        $records = Attendance::where('company_id', $companyId)
            ->where('staff_id', $staff->id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get();

        $workingDays = $start->daysInMonth;
        $baseSalary = (float) $staff->salary;
        $perDayRate = $workingDays > 0 ? round($baseSalary / $workingDays, 2) : 0;
        $paidFactor = (float) $records->sum('paid_factor');
        $payable = round($paidFactor * $perDayRate, 2);
        $unpaidDays = max(0.0, $workingDays
            - $paidFactor
            - $records->where('status', 'weekend')->count()
            - $records->where('status', 'holiday')->count());
        $suggestedDeduction = round($unpaidDays * $perDayRate, 2);

        return response()->json([
            'month' => $validated['month'],
            'staff_id' => $staff->id,
            'staff_name' => $staff->name,
            'working_days' => $workingDays,
            'base_salary' => $baseSalary,
            'per_day_rate' => $perDayRate,
            'paid_factor' => $paidFactor,
            'paid_days' => $paidFactor,
            'unpaid_days' => $unpaidDays,
            'attendance_payable' => $payable,
            'suggested_deduction' => $suggestedDeduction,
            'overtime_pending_minutes' => (int) $records->where('overtime_status', 'pending')->sum('overtime_minutes'),
            'overtime_approved_minutes' => (int) $records->sum('overtime_approved_minutes'),
            'counts' => [
                'present' => $records->where('status', 'present')->count(),
                'absent' => $records->where('status', 'absent')->count(),
                'half_day' => $records->where('status', 'half_day')->count(),
                'leave' => $records->where('status', 'leave')->count(),
                'holiday' => $records->where('status', 'holiday')->count(),
                'weekend' => $records->where('status', 'weekend')->count(),
            ],
        ]);
    }
}
