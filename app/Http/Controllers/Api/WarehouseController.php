<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WarehouseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->can('inventory.item.view')) {
            abort(403);
        }

        return response()->json(['data' => Warehouse::query()->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()?->can('inventory.item.create')) {
            abort(403);
        }
        $companyId = app('currentCompany')->id;
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('warehouses', 'code')->where('company_id', $companyId)],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $wh = Warehouse::create($data + ['is_active' => $data['is_active'] ?? true]);

        return response()->json($wh, 201);
    }
}
