<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A DMS rider name tied to a staff member by hand. */
class DmsRiderLink extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'rider_key', 'rider_name', 'staff_id', 'created_by'];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
