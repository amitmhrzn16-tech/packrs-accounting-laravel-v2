<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Accounting\SalaryRunService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollRunController extends Controller
{
    public function __construct(private readonly SalaryRunService $runner) {}

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()?->can('payroll.salary.post')) {
            abort(403);
        }

        $data = $request->validate([
            'month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'payment_method' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.staff_id' => ['required', 'string'],
            'lines.*.base_salary' => ['required', 'numeric', 'min:0'],
            'lines.*.bonus' => ['nullable', 'numeric', 'min:0'],
            'lines.*.deductions' => ['nullable', 'numeric', 'min:0'],
            'lines.*.advance_deduction' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $result = $this->runner->runForMonth(
                app('currentCompany'),
                $data['month'],
                $data['lines'],
                $data['payment_method'] ?? 'bank_transfer',
                $request->user(),
            );
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($result, 201);
    }
}
