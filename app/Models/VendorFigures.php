<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Each vendor's parcels and COD over the last month, kept for the marketing site. One row per company. */
class VendorFigures extends Model
{
    use HasUuids;

    protected $table = 'vendor_figures';

    protected $fillable = ['company_id', 'asked_at', 'from_date', 'to_date', 'lines', 'read_at', 'tried_at', 'problem', 'problems_asked_at', 'problems_read_at', 'problems_read_to'];

    protected $casts = [
        'asked_at' => 'datetime', 'from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d',
        'lines' => 'array', 'read_at' => 'datetime', 'tried_at' => 'datetime',
        'problems_asked_at' => 'datetime', 'problems_read_at' => 'datetime', 'problems_read_to' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
