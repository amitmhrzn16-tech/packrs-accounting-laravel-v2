<?php

namespace App\Services\Accounting;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

class StockValuationService
{
    public function generate(Company $company, ?int $warehouseId = null): array
    {
        $rows = DB::table('items')
            ->where('company_id', $company->id)
            ->where('type', 'inventory')
            ->where('is_active', true)
            ->orderBy('code')
            ->selectRaw('id, code, name, unit_of_measure, current_stock, current_avg_cost')
            ->get();

        $lines = [];
        $grand = BigDecimal::zero();

        foreach ($rows as $row) {
            $qty = BigDecimal::of((string) $row->current_stock);
            $cost = BigDecimal::of((string) $row->current_avg_cost);
            $value = $qty->multipliedBy($cost)->toScale(4, RoundingMode::HALF_UP);
            $grand = $grand->plus($value);

            $lines[] = [
                'item_id' => (int) $row->id,
                'code' => $row->code,
                'name' => $row->name,
                'unit_of_measure' => $row->unit_of_measure,
                'qty_on_hand' => (string) $qty->toScale(4, RoundingMode::HALF_UP),
                'avg_cost' => (string) $cost->toScale(4, RoundingMode::HALF_UP),
                'value' => (string) $value,
            ];
        }

        return [
            'base_currency' => $company->baseCurrency?->code,
            'warehouse_id' => $warehouseId,
            'lines' => $lines,
            'total_value' => (string) $grand->toScale(4, RoundingMode::HALF_UP),
        ];
    }
}
