<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FixedAssetCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FixedAssetCategoryController extends Controller
{
    public function index(Request $request, string $companyId): JsonResponse
    {
        return response()->json(
            FixedAssetCategory::query()
                ->where('company_id', $companyId)
                ->orderBy('name')
                ->get()
        );
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('fixed_asset_categories', 'name')->where('company_id', $companyId)],
            'default_useful_life_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'default_method' => ['nullable', Rule::in(['straight_line', 'declining_balance'])],
        ]);

        $category = FixedAssetCategory::create([
            'company_id' => $companyId,
            'name' => $data['name'],
            'default_useful_life_months' => $data['default_useful_life_months'] ?? 60,
            'default_method' => $data['default_method'] ?? 'straight_line',
        ]);

        return response()->json($category, 201);
    }

    public function update(Request $request, string $companyId, int $categoryId): JsonResponse
    {
        $category = FixedAssetCategory::query()
            ->where('company_id', $companyId)
            ->findOrFail($categoryId);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('fixed_asset_categories', 'name')->where('company_id', $companyId)->ignore($category->id)],
            'default_useful_life_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'default_method' => ['nullable', Rule::in(['straight_line', 'declining_balance'])],
        ]);

        $category->update($data);

        return response()->json($category->fresh());
    }

    public function destroy(Request $request, string $companyId, int $categoryId): JsonResponse
    {
        $category = FixedAssetCategory::query()
            ->where('company_id', $companyId)
            ->findOrFail($categoryId);

        if ($category->assets()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a category that still has assets. Reassign or remove those assets first.',
            ], 422);
        }

        $category->deletionReason = $request->input('reason');
        $category->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
