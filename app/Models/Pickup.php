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

    /** Looked up in the DMS while in practice: it would have been written there. */
    public const DMS_WOULD = 'would';

    /** Sent, and not seen in the DMS list yet. */
    public const DMS_SENDING = 'sending';

    public const DMS_DONE = 'done';

    /** Somebody has to look, and dms_note says why. */
    public const DMS_PERSON = 'person';

    protected $fillable = [
        'company_id', 'vendor_id', 'day', 'slot', 'status', 'rider_id', 'rider_why', 'chosen_by',
        'expected', 'inside', 'outside', 'picked_at', 'note', 'verified_by', 'verified_at',
        'dms_state', 'dms_note',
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

    /** Something was changed by hand here: it is looked at in the DMS again, unless it is there already. */
    public function changedForDms(): void
    {
        if (! $this->isDirty(['rider_id', 'inside', 'outside', 'status'])) {
            return;
        }
        if ($this->dms_state === self::DMS_DONE) {
            $this->fill(['dms_state' => self::DMS_PERSON, 'dms_note' => 'Changed here after it was written in the DMS, which still has the old one.']);
        } elseif ($this->dms_state !== self::DMS_SENDING) {
            $this->fill(['dms_state' => null, 'dms_note' => null]);
        }
    }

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
