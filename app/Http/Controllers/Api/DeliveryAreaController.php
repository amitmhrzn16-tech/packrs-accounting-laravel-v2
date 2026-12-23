<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DeliveryArea;
use App\Services\Dms\Sorting\AreaHistory;
use App\Services\Dms\Sorting\StarterAreas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The areas riders deliver, set from the Staff & Riders page. */
class DeliveryAreaController extends Controller
{
    /** GET /api/companies/{companyId}/delivery-areas */
    public function index(string $companyId): JsonResponse
    {
        return response()->json(['data' => DeliveryArea::with('riders:id,name,delivery_area_id,is_active')
            ->where('company_id', $companyId)->orderBy('name')->get()
            ->map(fn (DeliveryArea $a) => $this->row($a))]);
    }

    /**
     * GET …/delivery-areas/suggestions: where each rider really delivers.
     *
     * Read from parcels already delivered. It suggests; a person sets the area.
     */
    public function suggestions(string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);

        return response()->json(['data' => AreaHistory::placesByRider($companyId, $company->now()->toDateString())]);
    }

    /** POST …/delivery-areas/starter: the areas riders held in December 2026, once. */
    public function starter(string $companyId): JsonResponse
    {
        return response()->json(StarterAreas::fill(Company::findOrFail($companyId)), 201);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $area = DeliveryArea::create(['company_id' => $companyId] + $this->validated($request, $companyId));

        return response()->json($this->row($area), 201);
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $area = DeliveryArea::where('company_id', $companyId)->findOrFail($id);
        $area->update($this->validated($request, $companyId, $area));

        return response()->json($this->row($area));
    }

    private function validated(Request $request, string $companyId, ?DeliveryArea $area = null): array
    {
        $data = $request->validate([
            'name' => [$area ? 'sometimes' : 'required', 'string', 'max:120',
                Rule::unique('delivery_areas')->where('company_id', $companyId)->ignore($area?->id)],
            'places' => ['sometimes', 'nullable', 'array', 'max:60'],
            'places.*' => ['string', 'max:80'],
            'cover_area_ids' => ['sometimes', 'nullable', 'array', 'max:6'],
            'cover_area_ids.*' => ['string', 'distinct', Rule::exists('delivery_areas', 'id')->where('company_id', $companyId)],
        ], ['name.unique' => 'There is already an area with this name.']);

        if (isset($data['cover_area_ids'], $area) && in_array($area->id, $data['cover_area_ids'], true)) {
            abort(422, 'An area cannot cover for itself.');
        }

        return $data;
    }

    private function row(DeliveryArea $a): array
    {
        return [
            'id' => $a->id, 'name' => $a->name,
            'places' => $a->places ?? [], 'cover_area_ids' => $a->cover_area_ids ?? [],
            'riders' => $a->riders->where('is_active', true)->pluck('name')->values(),
        ];
    }
}
