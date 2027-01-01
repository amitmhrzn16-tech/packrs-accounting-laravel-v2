<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A vendor chosen to get a rebate. With no amounts of its own it gets those set for all of them. */
class VendorRebateRate extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'vendor_key', 'vendor_name', 'unit', 'steps'];

    protected $casts = ['steps' => 'array'];

    /** @return ?array{unit: string, steps: list<array{from: int, inside: float, branch: float, home: float}>} */
    public function own(): ?array
    {
        return $this->unit === null ? null : ['unit' => $this->unit, 'steps' => $this->steps ?? []];
    }
}
