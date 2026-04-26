<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LeaveRequestController extends Controller
{
    /**
     * Rider — list own leave requests.
     */
    public function riderIndex(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rows = LeaveRequest::where('staff_id', $staff->id)
            ->orderBy('start_date', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($rows);
    }

    /**
     * Rider — submit a new leave request.
     */
    public function riderStore(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'leave_type' => ['nullable', 'string', 'in:personal,sick,emergency,other'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $leave = LeaveRequest::create(array_merge($data, [
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            'leave_type' => $data['leave_type'] ?? 'personal',
            'status' => 'pending',
        ]));

        return response()->json($leave, 201);
    }

    /**
     * Admin — list leave requests for a company.
     */
    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'staff_id' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = LeaveRequest::with(['staff:id,name', 'reviewer:id,name'])
            ->where('company_id', $companyId);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }

        $rows = $query->orderBy('start_date', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json($rows);
    }

    public function approve(Request $request, string $companyId, string $id): JsonResponse
    {
        return $this->review($request, $companyId, $id, 'approved');
    }

    public function reject(Request $request, string $companyId, string $id): JsonResponse
    {
        return $this->review($request, $companyId, $id, 'rejected');
    }

    private function review(Request $request, string $companyId, string $id, string $status): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'review_comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $leave = LeaveRequest::where('company_id', $companyId)->findOrFail($id);
        $leave->update([
            'status' => $status,
            'review_comment' => $data['review_comment'] ?? null,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);

        return response()->json($leave->fresh(['staff:id,name', 'reviewer:id,name']));
    }
}
