<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'item_id', 'warehouse_id',
        'movement_date', 'qty', 'unit_cost', 'line_value',
        'running_qty', 'running_avg_cost',
        'source_type', 'source_id', 'journal_entry_id',
        'memo', 'created_by',
    ];

    protected $casts = [
        'movement_date' => 'date',
        'qty' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'line_value' => 'decimal:4',
        'running_qty' => 'decimal:4',
        'running_avg_cost' => 'decimal:4',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
