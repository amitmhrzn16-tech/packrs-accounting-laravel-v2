<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StoreItemRequest;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ItemController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->can('inventory.item.view')) {
            abort(403);
        }
        $items = Item::query()
            ->when($request->query('type'), fn ($q, $v) => $q->where('type', $v))
            ->when($request->query('q'), fn ($q, $v) => $q->where(fn ($x) => $x->where('code', 'like', "%{$v}%")->orWhere('name', 'like', "%{$v}%")))
            ->orderBy('code')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($items);
    }

    public function show(Request $request, string $companyId, int $itemId): JsonResponse
    {
        if (! $request->user()?->can('inventory.item.view')) {
            abort(403);
        }

        return response()->json(Item::query()->findOrFail($itemId));
    }

    public function store(StoreItemRequest $request): JsonResponse
    {
        $data = $request->validated();
        $item = Item::create($data + ['is_active' => $data['is_active'] ?? true]);

        return response()->json($item, 201);
    }

    public function update(StoreItemRequest $request, string $companyId, int $itemId): JsonResponse
    {
        if (! $request->user()?->can('inventory.item.edit')) {
            abort(403);
        }
        $item = Item::query()->findOrFail($itemId);
        $item->fill($request->validated())->save();

        return response()->json($item);
    }

    public function destroy(Request $request, string $companyId, int $itemId): JsonResponse
    {
        if (! $request->user()?->can('inventory.item.delete')) {
            abort(403);
        }
        $item = Item::query()->findOrFail($itemId);
        if ($item->movements()->exists()) {
            return response()->json(['error' => 'Item has stock movements; deactivate instead.'], 422);
        }
        $item->deletionReason = $request->input('reason');
        $item->delete();

        return response()->json(['deleted' => true]);
    }
}
