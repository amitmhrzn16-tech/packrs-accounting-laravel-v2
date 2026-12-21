<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A one-time code that ties a Slack user to the app user who generated it.
 *
 * Generated in the app, where the person is logged in and past 2FA; typed into
 * Slack as `/packrs link CODE`, where Slack's signature vouches for the Slack
 * side. Either half alone proves nothing, which is the point.
 */
class SlackLinkCode extends Model
{
    use HasUuids;

    public const TTL_MINUTES = 10;

    protected $fillable = ['company_id', 'user_id', 'code_hash', 'expires_at', 'used_at'];

    protected $hidden = ['code_hash'];

    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Issue a code, returning the only sight of it. Any earlier unused code
     * this person had for this company stops working.
     *
     * @return array{code: string, expires_at: Carbon}
     */
    public static function issue(string $companyId, string $userId): array
    {
        self::where('company_id', $companyId)
            ->where('user_id', $userId)
            ->whereNull('used_at')
            ->delete();

        // No 0/O or 1/I/L — it gets read off one screen and typed into another.
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $row = self::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'code_hash' => self::hash($code),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        return ['code' => $code, 'expires_at' => $row->expires_at];
    }

    public static function hash(string $code): string
    {
        return hash('sha256', Str::upper(trim($code)));
    }

    /** The live code matching what was typed, or null. */
    public static function findUsable(string $code): ?self
    {
        return self::with(['user', 'company'])
            ->where('code_hash', self::hash($code))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
    }
}
