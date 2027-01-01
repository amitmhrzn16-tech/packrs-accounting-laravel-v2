<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing one vendor was told: a day's summary, a COD payment, or a follow-up the marketing site asked for. */
class VendorNotice extends Model
{
    use HasUuids;

    public const DAY = 'day';

    public const PAID = 'paid';

    /** About the marketing site's own reference. Never followed by an SMS. */
    public const FOLLOW_UP = 'follow_up';

    public const SENT = 'sent';

    public const SMS = 'sms';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    protected $fillable = [
        'company_id', 'kind', 'about', 'vendor_ref', 'vendor_name', 'status', 'note', 'sms_text', 'message_id', 'sms_id',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(VendorMessage::class, 'message_id');
    }
}
