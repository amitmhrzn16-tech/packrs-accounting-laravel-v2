<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One report that was due, and what became of it. */
class DmsStatusReportRun extends Model
{
    use HasUuids;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const RETRYING = 'retrying';

    public const POSTED = 'posted';

    /** Somebody else's copy of this slot's report was already in the channel. */
    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    /** Minutes to wait after the first, second, … failure. One more try than waits. */
    public const RETRY_AFTER = [3, 5, 10, 20];

    protected $fillable = [
        'report_id', 'slot_at', 'manual', 'status', 'attempts', 'next_attempt_at',
        'started_at', 'finished_at', 'outbox', 'sent', 'scanned', 'counts', 'note',
    ];

    protected $casts = [
        'slot_at' => 'datetime',
        'manual' => 'boolean',
        'next_attempt_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'outbox' => 'array',
        'counts' => 'array',
    ];

    /** Customers' names and numbers, and only of use to the retry. */
    protected $hidden = ['outbox'];

    public function report(): BelongsTo
    {
        return $this->belongsTo(DmsStatusReport::class, 'report_id');
    }
}
