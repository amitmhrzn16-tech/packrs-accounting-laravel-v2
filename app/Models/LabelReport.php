<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One check of the day's labels against the DMS, with the Slack messages it
 * would send. In practice: nothing sends them, they show on the page.
 */
class LabelReport extends Model
{
    use HasUuids;

    /** On the company's own clock. */
    public const SLOTS = ['12:00', '15:00', '18:00'];

    /** A noon check in the evening helps nobody. */
    private const LATE_MINUTES = 170;

    protected $fillable = ['company_id', 'day', 'slot', 'made_at', 'clients', 'open', 'messages'];

    protected $casts = ['made_at' => 'datetime', 'clients' => 'array', 'open' => 'array', 'messages' => 'array'];

    /** Whether one is made within so many minutes: the time to read the chats for it. */
    public static function near(CarbonImmutable $local, int $minutes): bool
    {
        foreach (self::SLOTS as $slot) {
            $at = $local->setTimeFromTimeString($slot);
            if ($local->lt($at) && $local->gte($at->subMinutes($minutes))) {
                return true;
            }
        }

        return false;
    }

    /** The check whose time has come and that nobody made yet. */
    public static function due(string $companyId, CarbonImmutable $local): ?CarbonImmutable
    {
        foreach (array_reverse(self::SLOTS) as $slot) {
            $at = $local->setTimeFromTimeString($slot);
            if ($local->gte($at) && $local->lt($at->addMinutes(self::LATE_MINUTES))) {
                return self::where('company_id', $companyId)->where('day', $local->toDateString())->where('slot', $slot)->exists() ? null : $at;
            }
        }

        return null;
    }
}
