<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing a rider is told, in the app and on their phone. */
class RiderAlert extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'staff_id', 'kind', 'about', 'title', 'body', 'link', 'shown_at', 'read_at'];

    protected $casts = ['shown_at' => 'datetime', 'read_at' => 'datetime'];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
