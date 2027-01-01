<?php

namespace App\Models;

use App\Services\Vendors\Rebates\RebateRule;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A vendor chosen to get a rebate. With no amounts of its own it gets those set for all of them. */
class VendorRebateRate extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'vendor_key', 'vendor_name', 'unit', 'from_parcels', 'inside', 'branch', 'home'];

    protected $casts = ['from_parcels' => 'integer', 'inside' => 'float', 'branch' => 'float', 'home' => 'float'];

    /** @return ?array{unit: string, from: ?int, inside: float, branch: float, home: float} */
    public function own(): ?array
    {
        return $this->unit === null ? null : ['unit' => $this->unit, 'from' => $this->from_parcels] + RebateRule::rates($this->getAttributes());
    }
}
