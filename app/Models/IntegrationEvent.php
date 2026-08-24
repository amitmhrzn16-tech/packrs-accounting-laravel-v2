<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One line in a connection's activity log.
 *
 * Written for every attempt, not just failures: "nothing happened" and "it ran
 * and sent nothing" look identical from the outside otherwise, and that
 * ambiguity is what makes a quiet sync impossible to debug.
 */
class IntegrationEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const DIRECTION_PUSH = 'push';

    public const DIRECTION_INBOUND = 'inbound';

    public const DIRECTION_PULL = 'pull';

    public const STATUS_OK = 'ok';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    /** Partner error bodies can be entire HTML pages; keep the tail off the disk. */
    public const MESSAGE_LIMIT = 500;

    protected $fillable = [
        'connection_id',
        'company_id',
        'direction',
        'module',
        'action',
        'record_id',
        'status',
        'http_status',
        'message',
    ];

    protected $casts = [
        'http_status' => 'integer',
        'created_at' => 'datetime',
    ];

    public static function record(array $attributes): self
    {
        if (isset($attributes['message'])) {
            $attributes['message'] = Str::limit((string) $attributes['message'], self::MESSAGE_LIMIT);
        }

        return self::create($attributes);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(IntegrationConnection::class, 'connection_id');
    }
}
