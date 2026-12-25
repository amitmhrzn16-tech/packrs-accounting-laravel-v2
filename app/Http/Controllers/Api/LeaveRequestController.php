<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Services\Dms\Sorting\LeaveCover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

        $data = $this->validateLeavePayload($request);

        $leave = LeaveRequest::create(array_merge($data, [
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            'leave_type' => $data['leave_type'] ?? 'personal',
            'status' => 'pending',
            'days_count' => self::computeDaysCount($data),
        ]));

        return response()->json($leave, 201);
    }

    /**
     * Admin — create a leave request on behalf of a staff (e.g. retroactive).
     */
    public function adminStore(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'staff_id' => ['required', 'string', 'exists:staff,id'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'is_half_day' => ['nullable', 'boolean'],
            'half_day_period' => ['nullable', 'in:first_half,second_half'],
            'leave_type' => ['nullable', 'string', 'in:personal,sick,emergency,other'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'in:pending,approved,rejected'],
        ]);

        if (! empty($data['is_half_day']) && $data['start_date'] !== $data['end_date']) {
            return response()->json(['message' => 'Half-day leaves must be a single date.'], 422);
        }

        $payload = [
            'company_id' => $companyId,
            'staff_id' => $data['staff_id'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'is_half_day' => (bool) ($data['is_half_day'] ?? false),
            'half_day_period' => $data['is_half_day'] ?? false ? ($data['half_day_period'] ?? 'first_half') : null,
            'leave_type' => $data['leave_type'] ?? 'personal',
            'reason' => $data['reason'] ?? null,
            'status' => $data['status'] ?? 'pending',
            'days_count' => self::computeDaysCount($data),
        ];
        if ($payload['status'] !== 'pending') {
            $payload['reviewed_by'] = $user->id;
            $payload['reviewed_at'] = now();
        }

        $leave = LeaveRequest::create($payload);

        if ($leave->status === 'approved') {
            AttendanceController::syncFromLeave($leave->fresh());
        }

        return response()->json($leave->fresh(['staff:id,name', 'reviewer:id,name']), 201);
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
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $leave = LeaveRequest::where('company_id', $companyId)->findOrFail($id);
        $leave->update([
            'status' => $status,
            'review_comment' => $data['review_comment'] ?? null,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);

        if ($status === 'rejected') {
            $leave->writeEntryLog('rejected', [], $data['reason'] ?? $data['review_comment'] ?? null);
        }
        if ($status === 'approved') {
            AttendanceController::syncFromLeave($leave->fresh());
        }

        return response()->json($leave->fresh(['staff:id,name', 'reviewer:id,name']));
    }

    /** GET …/leave-requests/{id}/cover: what this leave does to deliveries. Advice only. */
    public function cover(Request $request, string $companyId, string $id): JsonResponse
    {
        abort_unless($request->user()?->hasCompanyAccess($companyId), 403);

        return response()->json(LeaveCover::check(
            LeaveRequest::with('staff')->where('company_id', $companyId)->findOrFail($id)
        ));
    }

    private function validateLeavePayload(Request $request): array
    {
        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'is_half_day' => ['nullable', 'boolean'],
            'half_day_period' => ['nullable', 'in:first_half,second_half'],
            'leave_type' => ['nullable', 'string', 'in:personal,sick,emergency,other'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($data['is_half_day']) && $data['start_date'] !== $data['end_date']) {
            abort(422, 'Half-day leaves must be a single date.');
        }

        $data['is_half_day'] = (bool) ($data['is_half_day'] ?? false);
        $data['half_day_period'] = $data['is_half_day']
            ? ($data['half_day_period'] ?? 'first_half')
            : null;

        return $data;
    }

    private static function computeDaysCount(array $data): float
    {
        if (! empty($data['is_half_day'])) {
            return 0.5;
        }
        $start = Carbon::parse($data['start_date']);
        $end = Carbon::parse($data['end_date']);

        return (float) ($start->diffInDays($end) + 1);
    }
}
