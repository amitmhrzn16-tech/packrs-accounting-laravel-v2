<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A part of the city that one rider, or a few, deliver. */
class DeliveryArea extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'name', 'places', 'cover_area_ids'];

    protected $casts = ['places' => 'array', 'cover_area_ids' => 'array'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function riders(): HasMany
    {
        return $this->hasMany(Staff::class, 'delivery_area_id');
    }
}
