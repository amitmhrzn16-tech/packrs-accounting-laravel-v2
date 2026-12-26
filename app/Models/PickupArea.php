<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Who picks up in a delivery area, and who goes when they are away. */
class PickupArea extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'area_id', 'rider_id', 'backup_id'];
}
