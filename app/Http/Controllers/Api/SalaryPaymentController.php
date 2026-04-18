<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SalaryPayment;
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
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = SalaryPayment::where('company_id', $companyId)
            ->with('staff', 'createdByUser');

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
            'payment_method' => 'nullable|string|max:100',
            'reference_no' => 'nullable|string|max:100',
            'status' => 'required|in:pending,paid,rejected,partial',
            'paid_date' => 'nullable|date_format:Y-m-d',
        ]);

        $bonus = $validated['bonus'] ?? 0;
        $deductions = $validated['deductions'] ?? 0;
        $advanceDeduction = $validated['advance_deduction'] ?? 0;
        $baseSalary = $validated['base_salary'];

        $netAmount = $baseSalary + $bonus - $deductions - $advanceDeduction;

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;
        $validated['net_amount'] = max(0, $netAmount);

        $salaryPayment = SalaryPayment::create($validated);
        $salaryPayment->load('staff', 'createdByUser');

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
