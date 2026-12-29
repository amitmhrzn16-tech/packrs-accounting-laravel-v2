<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\ParcelSortingSetting;
use App\Models\RiderAreaPeriod;
use App\Models\Staff;
use App\Services\Dms\Sorting\AreaFigures;
use App\Services\Dms\Sorting\AreaHistory;
use App\Services\Dms\Sorting\PlaceFinder;
use App\Services\Dms\Sorting\StarterAreas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The areas riders deliver: their places, their riders and a year of parcels. */
class DeliveryAreaController extends Controller
{
    /** GET /api/companies/{companyId}/delivery-areas */
    public function index(string $companyId): JsonResponse
    {
        return response()->json(['data' => DeliveryArea::with('riders:staff.id,staff.name,staff.is_active')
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

    /** GET …/delivery-areas/year: a year of parcels by area and place. */
    public function year(string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $setting = ParcelSortingSetting::for($companyId);

        return response()->json(AreaFigures::forCompany($companyId, $company->now()->toDateString()) + [
            'counting' => $setting->count_year, 'count_note' => $setting->count_note,
        ]);
    }

    /** GET …/delivery-areas/riders: who can be given an area. Names and areas, nothing else from Staff. */
    public function riders(string $companyId): JsonResponse
    {
        return response()->json(['data' => $this->riderQuery($companyId)
            ->with('areas:delivery_areas.id,delivery_areas.name')->orderBy('name')->get()
            ->map(fn (Staff $r) => $this->rider($r))]);
    }

    /** PUT …/delivery-areas/riders/{staffId}: the areas one rider delivers. */
    public function setRider(Request $request, string $companyId, string $staffId): JsonResponse
    {
        $rider = $this->riderQuery($companyId)->findOrFail($staffId);
        $data = $request->validate([
            'area_ids' => ['present', 'array', 'max:20'],
            'area_ids.*' => ['string', 'distinct', Rule::exists('delivery_areas', 'id')->where('company_id', $companyId)],
        ]);

        // Somebody with areas of their own is no longer the relief rider.
        $rider->update(['is_relief_rider' => false]);
        RiderAreaPeriod::change($rider, $data['area_ids'], $rider->company->now()->toDateString());

        return response()->json($this->rider($rider->load('areas:delivery_areas.id,delivery_areas.name')));
    }

    /** PUT …/delivery-areas/year: count the parcels of the last year, at night, or stop. */
    public function countYear(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate(['counting' => ['required', 'boolean']]);
        $setting = ParcelSortingSetting::for($companyId);
        $setting->fill(['count_year' => $data['counting']])->save();

        return response()->json(['counting' => $setting->count_year]);
    }

    /** POST …/delivery-areas/starter: the areas of December 2026, once. */
    public function starter(string $companyId): JsonResponse
    {
        return response()->json(StarterAreas::fill(Company::findOrFail($companyId)), 201);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $data = $this->validated($request, $companyId);
        // "Balkot, Naya Thimi" says which places it means.
        $data['places'] ??= array_values(array_filter(array_map('trim', preg_split('/,|&|\band\b/i', $data['name']) ?: [])));
        $area = DB::transaction(function () use ($companyId, $data) {
            $area = DeliveryArea::create(['company_id' => $companyId] + $data);
            $this->takeFromOthers($area);

            return $area;
        });

        return response()->json($this->row($area), 201);
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $area = DeliveryArea::where('company_id', $companyId)->findOrFail($id);
        $data = $this->validated($request, $companyId, $area);
        DB::transaction(function () use ($area, $data) {
            $area->update($data);
            $this->takeFromOthers($area);
        });

        return response()->json($this->row($area));
    }

    /** DELETE …/delivery-areas/{id}: its places and riders are left without an area. */
    public function destroy(string $companyId, string $id): JsonResponse
    {
        $area = DeliveryArea::where('company_id', $companyId)->findOrFail($id);
        DB::transaction(function () use ($area) {
            foreach ($this->others($area) as $other) {
                $covers = array_values(array_diff($other->cover_area_ids ?? [], [$area->id]));
                if ($covers !== ($other->cover_area_ids ?? [])) {
                    $other->update(['cover_area_ids' => $covers]);
                }
            }
            $area->delete();
        });

        return response()->json(null, 204);
    }

    private function riderQuery(string $companyId): Builder
    {
        return Staff::where('company_id', $companyId)->where('is_active', true)
            ->whereRaw('LOWER(position) LIKE ?', ['%rider%']);
    }

    private function rider(Staff $r): array
    {
        return [
            'id' => $r->id, 'name' => $r->name, 'is_relief_rider' => $r->is_relief_rider,
            'areas' => $r->areas->map(fn (DeliveryArea $a) => ['id' => $a->id, 'name' => $a->name])->values(),
        ];
    }

    /** A place is in one area. Added to this one, it leaves the one it was in. */
    private function takeFromOthers(DeliveryArea $area): void
    {
        $mine = array_flip(array_map(PlaceFinder::key(...), $area->places ?? []));
        foreach ($this->others($area) as $other) {
            $left = array_values(array_filter($other->places ?? [], fn ($p) => ! isset($mine[PlaceFinder::key($p)])));
            if ($left !== ($other->places ?? [])) {
                $other->update(['places' => $left]);
            }
        }
    }

    private function others(DeliveryArea $area): Collection
    {
        return DeliveryArea::where('company_id', $area->company_id)->whereKeyNot($area->id)->get();
    }

    private function validated(Request $request, string $companyId, ?DeliveryArea $area = null): array
    {
        $data = $request->validate([
            'name' => [$area ? 'sometimes' : 'required', 'string', 'max:120',
                Rule::unique('delivery_areas')->where('company_id', $companyId)->ignore($area?->id)],
            'places' => ['sometimes', 'nullable', 'array', 'max:120'],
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
