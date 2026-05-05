<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\AttendanceChangeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceChangeRequestController extends Controller
{
    private const ALLOWED_FIELDS = [
        'status', 'half_day_period', 'check_in', 'check_out', 'hours', 'notes',
    ];

    /**
     * List change requests for a company.
     * Approvers see everything; everyone else only sees their own submissions.
     */
    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = AttendanceChangeRequest::with([
            'requester:id,name',
            'reviewer:id,name',
            'attendance:id,staff_id,date,status,half_day_period,check_in,check_out,hours,notes',
            'attendance.staff:id,name',
        ])->where('company_id', $companyId);

        if (! $user->hasFeatureAccess($companyId, 'attendance', 'approve')) {
            $query->where('requested_by', $user->id);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return response()->json(
            $query->orderBy('created_at', 'desc')
                ->paginate((int) ($validated['per_page'] ?? 20))
        );
    }

    /**
     * Submit a change request against an existing attendance row.
     */
    public function store(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $payload = $request->all();
        foreach (['check_in', 'check_out'] as $tf) {
            $val = $payload['requested_changes'][$tf] ?? null;
            if ($val === '' || $val === null) {
                continue;
            }
            if (is_string($val) && preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $val, $m)) {
                $payload['requested_changes'][$tf] = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
            }
        }
        $request->merge($payload);

        $data = $request->validate([
            'attendance_id' => ['required', 'string', 'exists:attendances,id'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'requested_changes' => ['required', 'array', 'min:1'],
            'requested_changes.status' => ['nullable', 'in:present,absent,half_day,leave,holiday,weekend'],
            'requested_changes.half_day_period' => ['nullable', 'in:first_half,second_half'],
            'requested_changes.check_in' => ['nullable', 'date_format:H:i'],
            'requested_changes.check_out' => ['nullable', 'date_format:H:i'],
            'requested_changes.hours' => ['nullable', 'numeric', 'between:0,24'],
            'requested_changes.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $attendance = Attendance::where('company_id', $companyId)
            ->findOrFail($data['attendance_id']);

        $changes = array_intersect_key($data['requested_changes'], array_flip(self::ALLOWED_FIELDS));
        if (empty($changes)) {
            return response()->json(['message' => 'No changes to apply.'], 422);
        }

        $req = AttendanceChangeRequest::create([
            'company_id' => $companyId,
            'attendance_id' => $attendance->id,
            'requested_by' => $user->id,
            'requested_changes' => $changes,
            'reason' => $data['reason'] ?? null,
            'status' => 'pending',
        ]);

        return response()->json(
            $req->fresh(['requester:id,name', 'attendance.staff:id,name']),
            201
        );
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
        if (! $user->hasFeatureAccess($companyId, 'attendance', 'approve')) {
            return response()->json(['message' => 'Only approvers can review attendance change requests.'], 403);
        }

        $data = $request->validate([
            'review_comment' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $req = AttendanceChangeRequest::where('company_id', $companyId)->findOrFail($id);
        if ($req->status !== 'pending') {
            return response()->json(['message' => 'This request has already been reviewed.'], 422);
        }

        DB::transaction(function () use ($req, $status, $user, $data) {
            $req->update([
                'status' => $status,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_comment' => $data['review_comment'] ?? null,
            ]);
            if ($status === 'rejected') {
                $req->writeEntryLog('rejected', [], $data['reason'] ?? $data['review_comment'] ?? null);
            }

            if ($status === 'approved') {
                $changes = array_intersect_key(
                    $req->requested_changes ?? [],
                    array_flip(self::ALLOWED_FIELDS)
                );
                if (! empty($changes)) {
                    if (array_key_exists('status', $changes)) {
                        $changes['paid_factor'] = AttendanceController::paidFactorFor($changes['status']);
                        if ($changes['status'] !== 'half_day') {
                            $changes['half_day_period'] = null;
                        }
                    }
                    $changes['marked_by'] = $user->id;
                    $req->attendance?->update($changes);
                }
            }
        });

        return response()->json(
            $req->fresh([
                'requester:id,name',
                'reviewer:id,name',
                'attendance:id,staff_id,date,status,half_day_period,check_in,check_out,hours,notes',
                'attendance.staff:id,name',
            ])
        );
    }
}
