<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One visit to one vendor: which rider, and what they brought back. */
class Pickup extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'pickups';

    public const SCHEDULED = 'scheduled';

    public const PICKED = 'picked';

    public const MISSED = 'missed';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'company_id', 'vendor_id', 'day', 'slot', 'status', 'rider_id', 'rider_why', 'chosen_by',
        'expected', 'inside', 'outside', 'picked_at', 'note', 'verified_by', 'verified_at',
    ];

    protected $casts = [
        'day' => 'date:Y-m-d',
        'expected' => 'integer',
        'inside' => 'integer',
        'outside' => 'integer',
        'picked_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    protected $attributes = ['status' => self::SCHEDULED];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(DmsVendorAccount::class, 'vendor_id');
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'rider_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
