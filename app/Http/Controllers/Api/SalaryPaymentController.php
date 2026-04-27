<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\AdvanceRecovery;
use App\Models\SalaryPayment;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalaryPaymentController extends Controller
{
    /**
     * List salary payments with filters and pagination.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'nullable|string',
            'month' => 'nullable|date_format:Y-m',
            'status' => 'nullable|in:pending,paid,rejected,partial',
            'search' => 'nullable|string|max:255',
            'include_inactive' => 'nullable|boolean',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = SalaryPayment::where('company_id', $companyId)
            ->with('staff', 'createdByUser');

        if (empty($validated['include_inactive'])) {
            $query->whereHas('staff', function ($q) {
                $q->where('is_active', true);
            });
        }

        if (!empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        if (!empty($validated['month'])) {
            $query->where('month', $validated['month']);
        }

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['search'])) {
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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'staff_id' => 'required|string|exists:staff,id',
            'month' => 'required|date_format:Y-m',
            'base_salary' => 'required|numeric|min:0',
            'bonus' => 'nullable|numeric|min:0',
            'deductions' => 'nullable|numeric|min:0',
            'advance_deduction' => 'nullable|numeric|min:0',
            'advance_recoveries' => 'sometimes|array',
            'advance_recoveries.*.advance_id' => 'required_with:advance_recoveries|string|exists:advance_payments,id',
            'advance_recoveries.*.amount' => 'required_with:advance_recoveries|numeric|min:0.01',
            'payment_method' => 'nullable|string|max:100',
            'reference_no' => 'nullable|string|max:100',
            'status' => 'required|in:pending,paid,rejected,partial',
            'paid_date' => 'nullable|date_format:Y-m-d',
            'bonus_lines' => 'nullable|array',
            'bonus_lines.*.label' => 'required_with:bonus_lines|string|max:100',
            'bonus_lines.*.amount' => 'required_with:bonus_lines|numeric|min:0',
            'deduction_lines' => 'nullable|array',
            'deduction_lines.*.label' => 'required_with:deduction_lines|string|max:100',
            'deduction_lines.*.amount' => 'required_with:deduction_lines|numeric|min:0',
        ]);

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
        if (!$request->user()->hasCompanyAccess($companyId)) {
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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $salaryPayment = SalaryPayment::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'staff_id' => 'sometimes|required|string|exists:staff,id',
            'month' => 'sometimes|required|date_format:Y-m',
            'base_salary' => 'sometimes|required|numeric|min:0',
            'bonus' => 'sometimes|nullable|numeric|min:0',
            'deductions' => 'sometimes|nullable|numeric|min:0',
            'advance_deduction' => 'sometimes|nullable|numeric|min:0',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'reference_no' => 'sometimes|nullable|string|max:100',
            'status' => 'sometimes|required|in:pending,paid,rejected,partial',
            'paid_date' => 'sometimes|nullable|date_format:Y-m-d',
            'bonus_lines' => 'sometimes|nullable|array',
            'bonus_lines.*.label' => 'required_with:bonus_lines|string|max:100',
            'bonus_lines.*.amount' => 'required_with:bonus_lines|numeric|min:0',
            'deduction_lines' => 'sometimes|nullable|array',
            'deduction_lines.*.label' => 'required_with:deduction_lines|string|max:100',
            'deduction_lines.*.amount' => 'required_with:deduction_lines|numeric|min:0',
        ]);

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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (!$request->user()->canApprove()) {
            return response()->json(['message' => 'Only admins or accountants can approve entries'], 403);
        }
        $entry = SalaryPayment::where('company_id', $companyId)->with('staff')->findOrFail($id);
        $entry->updateQuietly(['status' => 'paid']);
        $entry->writeEntryLog('approved');
        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_SALARIES, 'Salary approved', [
            'Staff' => optional($entry->staff)->name,
            'Month' => $entry->month,
            'Net' => number_format((float) $entry->net_amount, 2),
            'Approved by' => $request->user()->name ?? $request->user()->email,
        ], '#22c55e');
        return response()->json($entry->fresh());
    }

    public function reject(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if (!$request->user()->canApprove()) {
            return response()->json(['message' => 'Only admins or accountants can reject entries'], 403);
        }
        $entry = SalaryPayment::where('company_id', $companyId)->with('staff')->findOrFail($id);
        $entry->updateQuietly(['status' => 'rejected']);
        $entry->writeEntryLog('rejected');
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
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_month' => 'nullable|date_format:Y-m',
            'end_month' => 'nullable|date_format:Y-m|after_or_equal:start_month',
        ]);

        $query = SalaryPayment::where('company_id', $companyId);

        if (!empty($validated['start_month'])) {
            $query->where('month', '>=', $validated['start_month']);
        }

        if (!empty($validated['end_month'])) {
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
}
