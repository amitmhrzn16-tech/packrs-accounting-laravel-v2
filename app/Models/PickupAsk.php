<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One vendor, one morning: were they asked, and what did they say? */
class PickupAsk extends Model
{
    use HasUuids;

    public const WAITING = 'waiting';

    public const YES = 'yes';

    public const NO = 'no';

    /** They wrote something, and a person has to read it. */
    public const UNCLEAR = 'unclear';

    /** Nothing by closing time. */
    public const SILENT = 'silent';

    protected $fillable = [
        'company_id', 'vendor_id', 'day', 'status', 'slots', 'parcels',
        'asked_at', 'asked_again_at', 'answered_at', 'answered_by', 'answer', 'note',
    ];

    protected $casts = [
        'day' => 'date:Y-m-d',
        'parcels' => 'integer',
        'asked_at' => 'datetime',
        'asked_again_at' => 'datetime',
        'answered_at' => 'datetime',
    ];

    protected $attributes = ['status' => self::WAITING];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(DmsVendorAccount::class, 'vendor_id');
    }
}
