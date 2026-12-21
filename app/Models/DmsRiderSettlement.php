<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One rider's day: COD the DMS says they delivered, against what they handed
 * in, and the journal entry drafted for it.
 */
class DmsRiderSettlement extends Model
{
    use HasUuids;

    public const STATUS_MATCHED = 'matched';

    public const STATUS_SHORT = 'short';

    public const STATUS_OVER = 'over';

    public const STATUS_NOT_HANDED_IN = 'not_handed_in';

    /** The DMS names a rider no staff record matches. */
    public const STATUS_UNKNOWN_RIDER = 'unknown_rider';

    public const POSTING_OFF = 'off';

    public const POSTING_DRAFT = 'draft';

    public const POSTING_POSTED = 'posted';

    public const POSTING_NEEDS_REVIEW = 'needs_review';

    public const POSTING_ERROR = 'error';

    protected $fillable = [
        'company_id',
        'date',
        'rider_name',
        'rider_key',
        'staff_id',
        'assigned_count',
        'delivered_count',
        'delivered_cod',
        'daily_collection_id',
        'handed_cash',
        'handed_fonepay',
        'handed_total',
        'difference',
        'status',
        'journal_entry_id',
        'posting_status',
        'posted_amount',
        'posting_note',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'delivered_cod' => 'decimal:2',
        'handed_cash' => 'decimal:2',
        'handed_fonepay' => 'decimal:2',
        'handed_total' => 'decimal:2',
        'difference' => 'decimal:2',
        'posted_amount' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
