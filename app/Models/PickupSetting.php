<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's switches and times for vendor pickups. Everything starts off. */
class PickupSetting extends Model
{
    use HasUuids;

    /** The app sends nothing. Shops answer on their own link, which can stay pinned in their group. */
    public const LINK = 'link';

    public const WHATSAPP = 'whatsapp';

    public const SMS = 'sms';

    public const DMS_OFF = 'off';

    /** Looks everything up in the DMS and sends nothing. */
    public const DMS_PRACTICE = 'practice';

    public const DMS_LIVE = 'live';

    protected $fillable = [
        'company_id', 'enabled', 'send_by', 'ask_again', 'confirm_on', 'saturdays',
        'ask_at', 'again_at', 'list_at', 'close_at',
        'slack_enabled', 'slack_channel_id', 'list_posted_on', 'last_posted_on', 'last_note',
        'dms_mode', 'dms_note',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'ask_again' => 'boolean',
        'confirm_on' => 'boolean',
        'saturdays' => 'boolean',
        'slack_enabled' => 'boolean',
        'list_posted_on' => 'date:Y-m-d',
        'last_posted_on' => 'date:Y-m-d',
    ];

    protected $attributes = [
        'enabled' => false, 'send_by' => self::LINK, 'ask_again' => true, 'confirm_on' => false, 'saturdays' => false,
        'ask_at' => '08:00', 'again_at' => '09:30', 'list_at' => '10:00', 'close_at' => '12:00', 'slack_enabled' => false,
        'dms_mode' => self::DMS_OFF,
    ];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
