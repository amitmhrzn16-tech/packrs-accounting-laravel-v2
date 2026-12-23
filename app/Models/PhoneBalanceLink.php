<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * The private link a person's phone widgets read their companies' figures from:
 * /phone/balances, and with the same secret /phone/money.
 *
 * Whoever holds the link sees them, with no sign-in and no PIN, because a widget
 * has nowhere to ask for either. So the link is random, kept only as a hash, can
 * be replaced or switched off, and reads nothing its owner could not open today.
 */
class PhoneBalanceLink extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'enabled'];

    protected $hidden = ['secret_hash'];

    protected $casts = [
        'enabled' => 'boolean',
        'issued_at' => 'datetime',
        'last_read_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Put a new secret on this row, which ends the link before it.
     *
     * @return string the full link, which cannot be shown again
     */
    public function issue(): string
    {
        $secret = Str::random(48);

        $this->forceFill([
            'secret_hash' => self::hash($secret),
            'issued_at' => now(),
            'last_read_at' => null,
            'enabled' => true,
        ])->save();

        // After the #, which no browser or app sends: the secret travels in a
        // header, so it stands in no server or proxy log.
        return url('/api/phone/balances').'#'.$secret;
    }

    public static function bySecret(string $secret): ?self
    {
        return self::where('secret_hash', self::hash($secret))->where('enabled', true)->first();
    }

    private static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }
}
