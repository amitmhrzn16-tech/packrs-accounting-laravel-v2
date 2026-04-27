<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\DailyCashPayment;
use App\Models\SalaryPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Rider-self read-only endpoints — surface admin-recorded entries
 * (daily cash, salary, advances) on the rider portal so the rider can
 * see what the company has logged against their account.
 */
class RiderSelfController extends Controller
{
    public function dailyCash(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rows = DailyCashPayment::where('staff_id', $staff->id)
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($rows);
    }

    public function salaryPayments(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rows = SalaryPayment::where('staff_id', $staff->id)
            ->orderBy('month', 'desc')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($rows);
    }

    public function advances(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rows = AdvancePayment::where('staff_id', $staff->id)
            ->orderBy('date', 'desc')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($rows);
    }
}
