<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One company's switch for online orders: off, practice or live. Starts off. */
class OnlineOrderSetting extends Model
{
    use HasUuids;

    public const MODES = ['off', 'practice', 'live'];

    protected $fillable = [
        'company_id', 'mode', 'start_from', 'category_id', 'payment_method', 'enabled_by', 'token_hash',
        'full_read_at', 'last_read_at', 'note', 'accept_short',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'start_from' => 'date', 'full_read_at' => 'datetime', 'last_read_at' => 'datetime', 'accept_short' => 'boolean',
    ];

    protected $attributes = ['mode' => 'off', 'accept_short' => false];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
