<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Complaint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ComplaintController extends Controller
{
    private const CATEGORIES = ['workplace', 'payroll', 'equipment', 'harassment', 'safety', 'other'];

    private const PRIORITIES = ['low', 'normal', 'high'];

    private const STATUSES = ['open', 'acknowledged', 'resolved', 'dismissed'];

    /**
     * Rider/Staff — list own complaints.
     */
    public function riderIndex(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rows = Complaint::where('staff_id', $staff->id)
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        // A rider sees their own complaint and its status, never the internal
        // review note (review_comment) or who reviewed it.
        $rows->getCollection()->transform(fn (Complaint $c) => $this->riderView($c));

        return response()->json($rows);
    }

    /**
     * Rider/Staff — submit a new complaint.
     */
    public function riderStore(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'priority' => ['nullable', 'string', 'in:'.implode(',', self::PRIORITIES)],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        $complaint = Complaint::create([
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            'subject' => $data['subject'],
            'category' => $data['category'] ?? 'other',
            'priority' => $data['priority'] ?? 'normal',
            'body' => $data['body'],
            'status' => 'open',
        ]);

        return response()->json($this->riderView($complaint), 201);
    }

    /**
     * What a rider is allowed to see of their own complaint: never the internal
     * review note or the reviewer's identity.
     *
     * @return array<string, mixed>
     */
    private function riderView(Complaint $complaint): array
    {
        return [
            'id' => $complaint->id,
            'subject' => $complaint->subject,
            'category' => $complaint->category,
            'priority' => $complaint->priority,
            'body' => $complaint->body,
            'status' => $complaint->status,
            'created_at' => $complaint->created_at?->toIso8601String(),
            'updated_at' => $complaint->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Admin (super_admin / company_admin) — list complaints for a company.
     */
    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId) || ! $user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', self::STATUSES)],
            'staff_id' => ['nullable', 'string'],
            'priority' => ['nullable', 'in:'.implode(',', self::PRIORITIES)],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = Complaint::with(['staff:id,name', 'reviewer:id,name'])
            ->where('company_id', $companyId);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }
        if (! empty($validated['priority'])) {
            $query->where('priority', $validated['priority']);
        }

        $rows = $query->orderBy('created_at', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json($rows);
    }

    /**
     * Admin — change a complaint's status (acknowledged / resolved / dismissed)
     * with an optional comment.
     */
    public function review(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId) || ! $user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'status' => ['required', 'in:acknowledged,resolved,dismissed,open'],
            'review_comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $complaint = Complaint::where('company_id', $companyId)->findOrFail($id);
        $complaint->update([
            'status' => $data['status'],
            'review_comment' => $data['review_comment'] ?? null,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);

        return response()->json($complaint->fresh(['staff:id,name', 'reviewer:id,name']));
    }

    /**
     * Admin — delete a complaint.
     */
    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId) || ! $user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $complaint = Complaint::where('company_id', $companyId)->findOrFail($id);
        $complaint->deletionReason = $request->input('reason');
        $complaint->delete();

        return response()->json(['message' => 'Complaint deleted']);
    }
}
