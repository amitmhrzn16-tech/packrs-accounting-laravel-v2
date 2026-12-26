<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A vendor's own key to the few tools an admin ticked for it (VendorTools). */
class VendorKey extends Model
{
    use HasUuids;

    public const PREFIX = 'packrs_vendor_';

    protected $fillable = [
        'company_id', 'vendor_id', 'name', 'token_hash', 'token_end', 'tools', 'daily_limit',
        'paused_at', 'ended_at', 'last_used_at', 'created_by',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'tools' => 'array',
        'daily_limit' => 'integer',
        'paused_at' => 'datetime',
        'ended_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function uses(): HasMany
    {
        return $this->hasMany(VendorKeyUse::class);
    }

    /** A new secret for this key. The old one stops working at once, and this is the only sight of the new one. */
    public function renew(): string
    {
        $token = self::PREFIX.Str::random(48);
        $this->forceFill(['token_hash' => self::hash($token), 'token_end' => substr($token, -4)]);

        return $token;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function state(): string
    {
        return $this->ended_at ? 'ended' : ($this->paused_at ? 'paused' : 'on');
    }
}
