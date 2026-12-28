<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** One source outside the app that the money check reads. Starts off. */
class MoneyFeed extends Model
{
    use HasUuids;

    /** Fonepay's payment mails: money coming in. */
    public const FONEPAY = 'fonepay';

    /** CorporatePAY's mails: money going out. */
    public const CORPORATEPAY = 'corporatepay';

    /** Bank statements dropped in a Slack channel. */
    public const SLACK = 'slack';

    /** Read by a script in the mailbox itself, which sends them here with a key. */
    public const MAIL = [self::FONEPAY, self::CORPORATEPAY];

    protected $fillable = [
        'company_id', 'kind', 'key_hash', 'key_made_at', 'enabled', 'enabled_by', 'slack_bot_token', 'slack_channel_id', 'heard_at', 'read_to', 'note',
    ];

    protected $casts = [
        'key_made_at' => 'datetime',
        'enabled' => 'boolean',
        'slack_bot_token' => EncryptedLegacyString::class,
        'heard_at' => 'datetime',
        'read_to' => 'datetime',
    ];

    protected $hidden = ['key_hash', 'slack_bot_token'];

    protected $attributes = ['enabled' => false];

    public static function for(string $companyId, string $kind): self
    {
        return self::firstOrNew(['company_id' => $companyId, 'kind' => $kind]);
    }

    /** A new key, shown this once. The one before stops working. */
    public function newKey(User $by): string
    {
        $key = 'pm_'.Str::random(48);
        $this->fill(['key_hash' => self::hash($key), 'key_made_at' => now(), 'enabled' => true, 'enabled_by' => $by->id, 'note' => null])->save();

        return $key;
    }

    public static function withKey(#[\SensitiveParameter] string $key): ?self
    {
        return str_starts_with($key, 'pm_')
            ? self::where('key_hash', self::hash($key))->whereIn('kind', self::MAIL)->where('enabled', true)->first()
            : null;
    }

    /** Its own bot token, or the one the DMS status report posts with. */
    public function token(): ?string
    {
        return $this->slack_bot_token
            ?: DmsStatusReport::where('company_id', $this->company_id)->first()?->slack_bot_token;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
