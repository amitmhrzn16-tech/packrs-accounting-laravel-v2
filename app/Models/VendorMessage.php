<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One WhatsApp message or SMS, from or to a vendor. */
class VendorMessage extends Model
{
    use HasUuids;

    public const WHATSAPP = 'whatsapp';

    public const SMS = 'sms';

    // In.
    public const WAITING = 'waiting';

    public const ANSWERED = 'answered';

    public const LEFT = 'left';

    // Out. `sending` is written before the call, so a crash can't send it twice.
    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const READ = 'read';

    public const FAILED = 'failed';

    /** Practice mode, or not the test phone: written down, not sent. */
    public const HELD = 'held';

    protected $fillable = [
        'company_id', 'phone', 'vendor_name', 'direction', 'channel', 'kind', 'status', 'body', 'provider_id', 'note', 'checked_at',
    ];

    protected $casts = ['checked_at' => 'datetime'];

    /** Did it go, as far as this server is concerned? Held counts: practice runs the whole way. */
    public function went(): bool
    {
        return in_array($this->status, [self::SENT, self::DELIVERED, self::READ, self::HELD], true);
    }
}
