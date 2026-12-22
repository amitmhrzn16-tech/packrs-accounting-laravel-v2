<?php

namespace App\Models;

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
 *
 * The figures are written by the NCM sync as it runs (NcmSyncService), never
 * by opening the link.
 */
class NcmBalanceLink extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'enabled', 'goal'];

    protected $hidden = ['secret_hash'];

    protected $casts = [
        'enabled' => 'boolean',
        'goal' => 'float',
        'pending_cod' => 'float',
        'pending_cod_parcels' => 'integer',
        'pending_value' => 'float',
        'pending_value_parcels' => 'integer',
        'read_at' => 'datetime',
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
            'enabled' => true,
        ])->save();

        return url("/api/ncm/balance/{$secret}");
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
     * Keep one read of NCM. All of it is replaced together, so what the link
     * shows is always one moment and never one page from now and one from then.
     *
     * @param  array{pending: array{orders:int, net:float}, value: ?float, undelivered: ?int}  $balance
     */
    public function record(array $balance): void
    {
        $this->forceFill([
            'pending_cod' => $balance['pending']['net'],
            'pending_cod_parcels' => $balance['pending']['orders'],
            'pending_value' => $balance['value'],
            'pending_value_parcels' => $balance['undelivered'],
            'read_at' => now(),
        ])->save();
    }

    /**
     * Start from the figure the sync already holds, so a new link has something
     * to show before the next sync. Only when it is newer than what is here.
     */
    public function startFrom(NcmConfig $config): void
    {
        $held = $config->pending_cod_fetched_at;

        if (! $held || ($this->read_at && $this->read_at->gte($held))) {
            return;
        }

        $this->forceFill([
            'pending_cod' => (float) $config->pending_cod_amount,
            'pending_cod_parcels' => $config->pending_cod_orders,
            'pending_value' => null,
            'pending_value_parcels' => null,
            'read_at' => $held,
        ]);
    }

    /**
     * What NCM paid on the last day it paid anything. It pays in batches of up
     * to 200 orders, so one payout is several transfers with the same date.
     *
     * @return array{amount: float, on: string}|null
     */
    public function lastPayout(): ?array
    {
        $on = NcmCodTransfer::where('company_id', $this->company_id)->max('transfer_date');

        if (! $on) {
            return null;
        }

        return [
            'amount' => round((float) NcmCodTransfer::where('company_id', $this->company_id)
                ->where('transfer_date', $on)->sum('amount'), 2),
            'on' => substr((string) $on, 0, 10),
        ];
    }
}
