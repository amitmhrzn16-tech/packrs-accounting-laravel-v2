<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Each vendor's last parcel and recent parcels, kept for the marketing site. One row per company. */
class VendorActivity extends Model
{
    use HasUuids;

    protected $table = 'vendor_activity';

    protected $fillable = ['company_id', 'asked_at', 'stretches', 'tried_at', 'problem'];

    protected $casts = ['asked_at' => 'datetime', 'stretches' => 'array', 'tried_at' => 'datetime'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
