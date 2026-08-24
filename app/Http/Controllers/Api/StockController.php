<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StoreStockAdjustmentRequest;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Accounting\StockMovementService;
use App\Services\Accounting\StockValuationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockController extends Controller
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly StockValuationService $valuation,
    ) {}

    public function movements(Request $request): JsonResponse
    {
        if (! $request->user()?->can('inventory.stock.view')) {
            abort(403);
        }

        $rows = StockMovement::query()
            ->with('item:id,code,name,unit_of_measure', 'warehouse:id,code,name')
            ->when($request->query('item_id'), fn ($q, $v) => $q->where('item_id', $v))
            ->when($request->query('warehouse_id'), fn ($q, $v) => $q->where('warehouse_id', $v))
            ->when($request->query('from'), fn ($q, $v) => $q->whereDate('movement_date', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->whereDate('movement_date', '<=', $v))
            ->orderByDesc('movement_date')
            ->orderByDesc('id')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($rows);
    }

    public function adjust(StoreStockAdjustmentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $company = app('currentCompany');
        $item = Item::query()->findOrFail($data['item_id']);
        $warehouse = isset($data['warehouse_id']) ? Warehouse::query()->find($data['warehouse_id']) : null;

        try {
            $movement = $data['direction'] === 'inbound'
                ? $this->movements->inbound(
                    company: $company, item: $item,
                    qty: (string) $data['qty'], unitCost: (string) $data['unit_cost'],
                    date: CarbonImmutable::parse($data['date']),
                    warehouse: $warehouse,
                    memo: $data['memo'] ?? null,
                    sourceType: 'StockAdjustment',
                    by: $request->user(),
                    postJournal: (bool) ($data['post_journal'] ?? true),
                )
                : $this->movements->outbound(
                    company: $company, item: $item,
                    qty: (string) $data['qty'],
                    date: CarbonImmutable::parse($data['date']),
                    warehouse: $warehouse,
                    memo: $data['memo'] ?? null,
                    sourceType: 'StockAdjustment',
                    by: $request->user(),
                    postJournal: (bool) ($data['post_journal'] ?? true),
                );
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($movement, 201);
    }

    public function valuation(Request $request): JsonResponse
    {
        if (! $request->user()?->can('inventory.stock.view')) {
            abort(403);
        }

        return response()->json($this->valuation->generate(
            app('currentCompany'),
            $request->query('warehouse_id') ? (int) $request->query('warehouse_id') : null,
        ));
    }
}
