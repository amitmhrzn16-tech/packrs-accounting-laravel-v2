<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FixedAsset;
use App\Services\Accounting\DepreciationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FixedAssetController extends Controller
{
    public function __construct(private readonly DepreciationService $depreciation) {}

    public function index(Request $request, string $companyId): JsonResponse
    {
        return response()->json(
            FixedAsset::query()
                ->where('company_id', $companyId)
                ->with('category')
                ->orderBy('code')
                ->paginate((int) $request->query('per_page', 50))
        );
    }

    public function show(Request $request, string $companyId, int $assetId): JsonResponse
    {
        return response()->json(
            FixedAsset::query()
                ->where('company_id', $companyId)
                ->with('category', 'schedules')
                ->findOrFail($assetId)
        );
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('fixed_assets', 'code')->where('company_id', $companyId)],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('fixed_asset_categories', 'id')->where('company_id', $companyId)],
            'acquisition_date' => ['required', 'date'],
            'acquisition_cost' => ['required', 'numeric', 'min:0'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'useful_life_months' => ['required', 'integer', 'min:1', 'max:1200'],
            'method' => ['nullable', Rule::in(['straight_line', 'declining_balance'])],
            'in_service_date' => ['nullable', 'date'],
        ]);

        $asset = FixedAsset::create($data + [
            'company_id' => $companyId,
            'current_book_value' => $data['acquisition_cost'],
            'accumulated_depreciation' => '0',
            'method' => $data['method'] ?? 'straight_line',
            'in_service_date' => $data['in_service_date'] ?? $data['acquisition_date'],
            'created_by' => $request->user()->id,
        ]);

        $this->depreciation->generateSchedule($asset);

        return response()->json($asset->load('category', 'schedules'), 201);
    }

    public function update(Request $request, string $companyId, int $assetId): JsonResponse
    {
        $asset = FixedAsset::query()->where('company_id', $companyId)->findOrFail($assetId);

        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:40', Rule::unique('fixed_assets', 'code')->where('company_id', $companyId)->ignore($asset->id)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('fixed_asset_categories', 'id')->where('company_id', $companyId)],
            'acquisition_date' => ['sometimes', 'required', 'date'],
            'acquisition_cost' => ['sometimes', 'required', 'numeric', 'min:0'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'useful_life_months' => ['sometimes', 'required', 'integer', 'min:1', 'max:1200'],
            'method' => ['nullable', Rule::in(['straight_line', 'declining_balance'])],
            'in_service_date' => ['nullable', 'date'],
        ]);

        $asset->update($data);

        return response()->json($asset->fresh(['category', 'schedules']));
    }

    public function destroy(Request $request, string $companyId, int $assetId): JsonResponse
    {
        $asset = FixedAsset::query()->where('company_id', $companyId)->findOrFail($assetId);
        $asset->deletionReason = $request->input('reason');
        $asset->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function runDepreciation(Request $request, string $companyId, int $assetId): JsonResponse
    {
        $data = $request->validate(['as_of' => ['required', 'date']]);
        $asset = FixedAsset::query()->where('company_id', $companyId)->findOrFail($assetId);
        $count = $this->depreciation->postDue($asset, CarbonImmutable::parse($data['as_of']), $request->user());

        return response()->json(['posted' => $count, 'asset' => $asset->fresh()]);
    }

    public function dispose(Request $request, string $companyId, int $assetId): JsonResponse
    {
        $data = $request->validate([
            'disposal_date' => ['required', 'date'],
            'proceeds' => ['required', 'numeric', 'min:0'],
        ]);
        $asset = FixedAsset::query()->where('company_id', $companyId)->findOrFail($assetId);
        try {
            $asset = $this->depreciation->dispose($asset, CarbonImmutable::parse($data['disposal_date']), (string) $data['proceeds'], $request->user());
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($asset->fresh());
    }

    public function register(Request $request, string $companyId): JsonResponse
    {
        $assets = FixedAsset::query()
            ->where('company_id', $companyId)
            ->with('category:id,name')
            ->whereNull('disposed_at')
            ->orderBy('code')
            ->get();

        $total = 0.0;
        $lines = $assets->map(function ($a) use (&$total) {
            $total += (float) $a->current_book_value;

            return [
                'asset_id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'category' => $a->category?->name,
                'acquisition_cost' => (string) $a->acquisition_cost,
                'accumulated_depreciation' => (string) $a->accumulated_depreciation,
                'current_book_value' => (string) $a->current_book_value,
                'method' => $a->method,
                'useful_life_months' => $a->useful_life_months,
            ];
        });

        return response()->json([
            'company_id' => $companyId,
            'lines' => $lines,
            'total_book_value' => number_format($total, 4, '.', ''),
        ]);
    }
}
