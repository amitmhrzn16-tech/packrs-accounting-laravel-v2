<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A company's key for tracking by mobile number on its website.
 *
 * Only the website's server holds the key. It is random, kept here only as a
 * hash, and can be replaced or switched off.
 */
class ParcelTrackingLink extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'enabled'];

    protected $hidden = ['secret_hash'];

    protected $casts = [
        'enabled' => 'boolean',
        'read_at' => 'datetime',
        'read_back_to' => 'date:Y-m-d',
        'issued_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Put a new key on this row, which ends the one before it.
     *
     * @return string the link to paste in the website, which cannot be shown again
     */
    public function issue(): string
    {
        $secret = Str::random(48);
        $this->forceFill(['secret_hash' => hash('sha256', $secret), 'issued_at' => now(), 'enabled' => true])->save();

        return url('/api/parcel-tracking').'?key='.$secret;
    }

    public static function bySecret(?string $secret): ?self
    {
        return blank($secret) ? null
            : self::where('secret_hash', hash('sha256', $secret))->where('enabled', true)->first();
    }
}
