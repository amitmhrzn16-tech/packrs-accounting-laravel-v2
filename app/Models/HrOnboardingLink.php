<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One company's link to its onboarding system.
 *
 * Both sides sign what they send with the one key. It is made here, shown once
 * inside the connection code, and replaced by connecting again.
 */
class HrOnboardingLink extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    /** Cache key: the totals were asked for a moment ago. */
    public const SUMMARY_TRIED = 'hr-onboarding-summary:';

    public string $entryLogModule = 'hr_onboarding';

    protected $fillable = ['company_id', 'site_url', 'created_by'];

    protected $hidden = ['key'];

    protected $casts = [
        'key' => 'encrypted',
        'summary' => 'array',
        'summary_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    /**
     * Not logged by itself: the totals are read every few minutes, and a log
     * of changes would hold the key. The controllers say what happened.
     */
    public static function bootLogsChangesToEntryLog(): void {}

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public static function for(string $companyId): ?self
    {
        return self::where('company_id', $companyId)->first();
    }

    /** @return string the connection code, which cannot be shown again */
    public function issue(): string
    {
        $key = Str::random(64);
        $this->forceFill(['key' => $key, 'last_seen_at' => null, 'last_error' => null, 'summary' => null, 'summary_at' => null])->save();

        Cache::forget(self::SUMMARY_TRIED.$this->id);

        return base64_encode((string) json_encode(['url' => url("/api/hr-onboarding/{$this->id}"), 'key' => $key], JSON_UNESCAPED_SLASHES));
    }
}
