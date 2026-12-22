<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A company's private NCM balance link and the last figures read for it.
 *
 * Whoever holds the link sees the figures, with no sign-in, because a phone
 * widget has nowhere to keep one. So the link is random, kept only as a hash,
 * and can be replaced or switched off.
 */
class NcmBalanceLink extends Model
{
    use HasUuids;

    /** Minutes between two reads of NCM. */
    public const EVERY_MINUTES = 30;

    /** The hours it reads in, on Nepal's clock. Nothing is delivered at night. */
    public const FROM = '08:00';

    public const UNTIL = '22:00';

    public const ZONE = 'Asia/Kathmandu';

    /** Refusals in a row before it stops, so NCM does not lock the account. */
    public const STOP_AFTER = 3;

    protected $fillable = ['company_id', 'enabled', 'goal'];

    protected $hidden = ['secret_hash'];

    protected $casts = [
        'enabled' => 'boolean',
        'goal' => 'float',
        'pending_cod' => 'float',
        'pending_cod_parcels' => 'integer',
        'pending_value' => 'float',
        'pending_value_parcels' => 'integer',
        'refusals' => 'integer',
        'read_at' => 'datetime',
        'last_attempted_at' => 'datetime',
        'stopped_at' => 'datetime',
        'issued_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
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
        ]);
        $this->startAgain();
        $this->save();

        return url("/api/ncm/balance/{$secret}");
    }

    /** Switch on, forget past refusals, and read at the next minute. */
    public function startAgain(): void
    {
        $this->forceFill([
            'enabled' => true,
            'refusals' => 0,
            'stopped_at' => null,
            'last_error' => null,
            'last_attempted_at' => null,
        ]);
    }

    public static function bySecret(string $secret): ?self
    {
        return self::where('secret_hash', self::hash($secret))->where('enabled', true)->first();
    }

    private static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Whether to read NCM now. A link that was just made or switched on is read
     * at once, at any hour, so whoever did it sees whether it works.
     */
    public function due(CarbonInterface $now): bool
    {
        if (! $this->enabled || $this->stopped_at) {
            return false;
        }

        if (! $this->last_attempted_at) {
            return true;
        }

        $clock = $now->copy()->setTimezone(self::ZONE)->format('H:i');

        // Compared to the minute: a run that starts a few seconds earlier than
        // the last one did must not wait a whole minute more.
        return $clock >= self::FROM
            && $clock <= self::UNTIL
            && $this->last_attempted_at->copy()->startOfMinute()->addMinutes(self::EVERY_MINUTES)->lte($now);
    }
}
