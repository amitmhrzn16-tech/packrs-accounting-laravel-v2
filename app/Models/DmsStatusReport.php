<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One company's DMS status report to Slack. */
class DmsStatusReport extends Model
{
    use HasUuids;

    /** When it goes out, on the company's own clock. */
    public const SLOTS = ['10:00', '18:00'];

    /**
     * How long after the hour we start while the Mac mini may still post. Its
     * reports have landed 3 to 9 minutes after the hour.
     */
    public const MAC_HEAD_START_MINUTES = 12;

    /** A morning report in the afternoon helps nobody. */
    public const GIVE_UP_AFTER_MINUTES = 180;

    protected $fillable = [
        'company_id', 'enabled', 'enabled_at', 'slack_bot_token', 'slack_channel_id',
        'wait_for_mac', 'followups_at',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'enabled_at' => 'datetime',
        'wait_for_mac' => 'boolean',
        'followups_at' => 'datetime',
        'slack_bot_token' => EncryptedLegacyString::class,
    ];

    /** Never serialise the token, whatever route returns this. */
    protected $hidden = ['slack_bot_token'];

    public function channelId(): string
    {
        return $this->slack_channel_id ?: (string) config('services.slack.dms_report_channel');
    }

    /** Today's slots whose time has come and has not passed by too far. */
    public function dueSlots(CarbonImmutable $now): array
    {
        $local = $now->setTimezone($this->company->timezoneName());
        $wait = $this->wait_for_mac ? self::MAC_HEAD_START_MINUTES : 0;

        return array_values(array_filter(
            array_map(fn (string $t) => $local->setTimeFromTimeString($t)->startOfMinute(), self::SLOTS),
            fn (CarbonImmutable $slot) => $local->greaterThanOrEqualTo($slot->addMinutes($wait))
                && $local->lessThan($slot->addMinutes(self::GIVE_UP_AFTER_MINUTES))
                // Switched on at noon does not mean send this morning's now.
                && $this->enabled_at !== null && $slot->greaterThanOrEqualTo($this->enabled_at),
        ));
    }

    /** The DMS connection it reads through: the courier's own, never a shop's. */
    public function dmsConfig(): ?DmsSyncConfig
    {
        return DmsSyncConfig::where('company_id', $this->company_id)
            ->whereNotNull('dms_base_url')
            ->get()
            ->first(fn (DmsSyncConfig $c) => ! $c->isVendorSide() && filled($c->dms_base_url)
                && $c->driver !== DmsSyncConfig::DRIVER_API);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(DmsStatusReportRun::class, 'report_id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(DmsStatusReportFollowup::class, 'report_id');
    }
}
