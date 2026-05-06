<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DailyCashPenalty;
use App\Models\DailyCashPenaltySetting;
use App\Services\DailyCashPenaltyService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DailyCashPenaltyController extends Controller
{
    public function __construct(private readonly DailyCashPenaltyService $service)
    {
    }

    public function getSettings(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::findOrFail($companyId);
        return response()->json($this->service->settingsFor($company));
    }

    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'timeframe' => ['nullable', 'in:monthly'],
            'tier1_count' => ['nullable', 'integer', 'min:0', 'max:31'],
            'tier1_amount' => ['nullable', 'numeric', 'min:0'],
            'tier2_count' => ['nullable', 'integer', 'min:0', 'max:31'],
            'tier2_amount' => ['nullable', 'numeric', 'min:0'],
            'tier3_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $company = Company::findOrFail($companyId);
        $settings = $this->service->settingsFor($company);
        $settings->fill($data)->save();

        return response()->json($settings->fresh());
    }

    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'staff_id' => ['nullable', 'string'],
            'status' => ['nullable', 'in:active,waived'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $query = DailyCashPenalty::with(['staff:id,name'])
            ->where('company_id', $companyId);

        if (! empty($validated['year'])) {
            $query->where('period_year', $validated['year']);
        }
        if (! empty($validated['month'])) {
            $query->where('period_month', $validated['month']);
        }
        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $rows = $query->orderBy('missed_date', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return response()->json($rows);
    }

    public function recompute(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $company = Company::findOrFail($companyId);
        $rows = $this->service->computeForMonth(
            $company,
            (int) $validated['year'],
            (int) $validated['month'],
            CarbonImmutable::now()->startOfDay(),
            $user->id,
        );

        return response()->json([
            'count' => $rows->count(),
            'total_amount' => (float) $rows->sum('amount'),
            'penalties' => $rows->load('staff:id,name'),
        ]);
    }

    public function waive(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $row = DailyCashPenalty::where('company_id', $companyId)->findOrFail($id);
        $row->update([
            'status' => 'waived',
            'notes' => $data['notes'] ?? $row->notes,
        ]);

        return response()->json($row->fresh());
    }
}
