<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A vendor as the DMS knows it, plus how we reach its data and where it lands
 * in the books.
 *
 * Credentials are only populated under the `vendor_key` auth mode; the other
 * two modes authenticate once with the company's master credential and leave
 * these null.
 */
class DmsVendorAccount extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'config_id',
        'dms_vendor_ref',
        'vendor_name',
        'phone',
        'api_key',
        'username',
        'password',
        'vendor_id',
        'cashout_vendor_name',
        'commission_rate',
        'is_active',
        'track_parcels',
        'last_synced_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'track_parcels' => 'boolean',
        'commission_rate' => 'decimal:4',
        'last_synced_at' => 'datetime',
        'api_key' => EncryptedLegacyString::class,
        'password' => EncryptedLegacyString::class,
    ];

    /** Credentials never leave the server, whatever route returns an account. */
    protected $hidden = ['api_key', 'password'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(DmsSyncConfig::class, 'config_id');
    }

    /** The in-app accounting record this DMS vendor maps onto, once mapped. */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function packages(): HasMany
    {
        return $this->hasMany(DmsPackage::class, 'dms_vendor_account_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(DmsVendorLedgerEntry::class, 'dms_vendor_account_id');
    }

    /**
     * Commission we take on this vendor's collected COD, as a fraction.
     * Null rate means no commission rather than zero-rated by accident — the
     * caller decides whether to skip the entry entirely.
     */
    public function commissionOn(float $collected): ?float
    {
        if ($this->commission_rate === null) {
            return null;
        }

        return round($collected * (float) $this->commission_rate, 2);
    }

    /** The name `cod_cashouts` rows use, falling back to the DMS's own name. */
    public function settlementName(): string
    {
        return $this->cashout_vendor_name ?: $this->vendor_name;
    }
}
