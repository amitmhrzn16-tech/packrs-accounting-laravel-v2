<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** How one vendor is asked about pickups, and who goes there. */
class PickupVendor extends Model
{
    use HasUuids;

    public const ASK = 'ask';

    /** A pickup every working day, so asking would only cost a message. */
    public const ALWAYS = 'always';

    public const NEVER = 'never';

    protected $fillable = ['company_id', 'vendor_id', 'ask', 'slot', 'rider_id', 'backup_id', 'area_id', 'answer_key'];

    protected $attributes = ['ask' => self::NEVER, 'slot' => 'morning'];

    protected static function booted(): void
    {
        static::creating(fn (self $v) => $v->answer_key ??= Str::random(24));
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(DmsVendorAccount::class, 'vendor_id');
    }

    public function link(): string
    {
        return rtrim((string) config('app.url'), '/')."/pickup/{$this->answer_key}";
    }
}
