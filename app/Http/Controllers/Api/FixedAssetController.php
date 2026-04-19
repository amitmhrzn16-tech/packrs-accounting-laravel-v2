<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Services\Accounting\DepreciationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FixedAssetController extends Controller
{
    public function __construct(private readonly DepreciationService $depreciation) {}

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->can('fixed_assets.asset.view')) {
            abort(403);
        }
        return response()->json(
            FixedAsset::query()->with('category')->orderBy('code')->paginate((int) $request->query('per_page', 50))
        );
    }

    public function show(Request $request, string $companyId, int $assetId): JsonResponse
    {
        if (! $request->user()?->can('fixed_assets.asset.view')) {
            abort(403);
        }
        return response()->json(FixedAsset::query()->with('category', 'schedules')->findOrFail($assetId));
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()?->can('fixed_assets.asset.create')) {
            abort(403);
        }
        $companyId = app('currentCompany')->id;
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
            'current_book_value' => $data['acquisition_cost'],
            'accumulated_depreciation' => '0',
            'method' => $data['method'] ?? 'straight_line',
            'in_service_date' => $data['in_service_date'] ?? $data['acquisition_date'],
            'created_by' => $request->user()->id,
        ]);

        $this->depreciation->generateSchedule($asset);

        return response()->json($asset->load('schedules'), 201);
    }

    public function runDepreciation(Request $request, string $companyId, int $assetId): JsonResponse
    {
        if (! $request->user()?->can('fixed_assets.depreciation.post')) {
            abort(403);
        }
        $data = $request->validate(['as_of' => ['required', 'date']]);
        $asset = FixedAsset::query()->findOrFail($assetId);
        $count = $this->depreciation->postDue($asset, CarbonImmutable::parse($data['as_of']), $request->user());
        return response()->json(['posted' => $count, 'asset' => $asset->fresh()]);
    }

    public function dispose(Request $request, string $companyId, int $assetId): JsonResponse
    {
        if (! $request->user()?->can('fixed_assets.asset.dispose')) {
            abort(403);
        }
        $data = $request->validate([
            'disposal_date' => ['required', 'date'],
            'proceeds' => ['required', 'numeric', 'min:0'],
        ]);
        $asset = FixedAsset::query()->findOrFail($assetId);
        try {
            $asset = $this->depreciation->dispose($asset, CarbonImmutable::parse($data['disposal_date']), (string) $data['proceeds'], $request->user());
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        return response()->json($asset->fresh());
    }

    public function register(Request $request): JsonResponse
    {
        if (! $request->user()?->can('fixed_assets.asset.view')) {
            abort(403);
        }

        $companyId = app('currentCompany')->id;

        $assets = FixedAsset::query()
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
