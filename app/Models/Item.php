<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Item extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id', 'code', 'name', 'description', 'type',
        'unit_of_measure',
        'default_sales_price', 'default_purchase_price',
        'sales_account_id', 'purchase_account_id',
        'inventory_account_id', 'cogs_account_id',
        'tax_rate_id', 'reorder_level',
        'current_stock', 'current_avg_cost',
        'is_active',
    ];

    protected $casts = [
        'default_sales_price' => 'decimal:4',
        'default_purchase_price' => 'decimal:4',
        'reorder_level' => 'decimal:4',
        'current_stock' => 'decimal:4',
        'current_avg_cost' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function salesAccount()
    {
        return $this->belongsTo(Account::class, 'sales_account_id');
    }

    public function purchaseAccount()
    {
        return $this->belongsTo(Account::class, 'purchase_account_id');
    }

    public function inventoryAccount()
    {
        return $this->belongsTo(Account::class, 'inventory_account_id');
    }

    public function cogsAccount()
    {
        return $this->belongsTo(Account::class, 'cogs_account_id');
    }

    public function taxRate()
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function isInventory(): bool
    {
        return $this->type === 'inventory';
    }
}
