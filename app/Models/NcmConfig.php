<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Per-company Nepal Can Move vendor-API credentials and endpoint layout.
 *
 * Paths are stored rather than hardcoded: the NCM contract could not be
 * verified when this was written, so a wrong path is fixed in Settings instead
 * of in a release. The accessors below supply NCM's documented defaults.
 */
class NcmConfig extends Model
{
    use HasUuids;

    public const ENV_DEMO = 'demo';

    public const ENV_PRODUCTION = 'production';

    public const BASE_URLS = [
        self::ENV_DEMO => 'https://demo.nepalcanmove.com',
        self::ENV_PRODUCTION => 'https://portal.nepalcanmove.com',
    ];

    /**
     * Default keyword → bucket classification for NCM's free-text delivery
     * status. Matched case-insensitively as substrings, first bucket wins in
     * the order listed here.
     */
    /**
     * Keyword buckets for NCM's free-text delivery status.
     *
     * Note what the `released` row can and cannot do: the vendor portal's order
     * list carries delivery statuses only (Delivered, Dispatched, Sent to
     * Vendor, …) and never a settlement state, so nothing in a scraped order can
     * ever match these keywords. Releases have to come from the settlement feed
     * or a webhook — see hasReleaseFeed(). Leaving the row here is deliberate:
     * an account whose statuses do carry payment wording still classifies.
     */
    public const DEFAULT_STATUS_MAP = [
        // A finished return: the parcel came back, so its COD is never
        // collected. The steps on the way back are STILL_WITH_NCM, below.
        'cancelled' => ['cancel', 'return', 'rto', 'reject', 'destroyed', 'lost', 'sent to vendor'],
        'released' => ['paid', 'released', 'settled', 'payment sent', 'cashout', 'transferred'],
        'cod_pending' => ['delivered', 'completed', 'collected', 'received by customer'],
        'in_transit' => ['pickup', 'picked', 'transit', 'sent for delivery', 'dispatch', 'arrived', 'pending', 'created'],
    ];

    /**
     * Statuses of a parcel NCM still has, whatever the words in them suggest.
     *
     * Matched whole and before the keyword map, because the map reads them
     * wrong: "Returned to Warehouse" and "Sent to Vendor" are steps of a return
     * that has not arrived, and "Drop off Order Collected" is a parcel NCM has
     * just received, not COD it has collected. NCM counts all three in its
     * Pending Value, and "In transit" is compared with that figure.
     */
    public const STILL_WITH_NCM = [
        'returned to warehouse',
        'sent to vendor',
        'drop off order collected',
    ];

    protected $fillable = [
        'company_id',
        'environment',
        'base_url',
        'orders_path',
        'orders_from_param',
        'orders_to_param',
        'order_detail_path',
        'statuses_path',
        'branches_path',
        'api_token',
        'webhook_secret',
        'webhook_registered_at',
        'webhook_last_received_at',
        'portal_base_url',
        'portal_login_path',
        'portal_orders_path',
        'portal_email',
        'portal_password',
        'cod_release_threshold',
        'cod_release_auto_ticket',
        'cod_release_alerted_at',
        'pending_cod_amount',
        'pending_cod_orders',
        'pending_cod_fetched_at',
        'cod_last_attempted_at',
        'cod_last_error',
        'enter_transfers',
        'enter_from',
        'enter_set_by',
        'transfers_requested_from',
        'transfers_requested_to',
        'transfers_requested_at',
        'transfers_pulled_at',
        'vendor_email',
        'status_map',
        'sync_enabled',
        'sync_frequency',
        'last_sync_at',
    ];

    protected $casts = [
        'sync_enabled' => 'boolean',
        'cod_release_auto_ticket' => 'boolean',
        'cod_release_threshold' => 'decimal:2',
        'cod_release_alerted_at' => 'datetime',
        'pending_cod_amount' => 'decimal:2',
        'pending_cod_fetched_at' => 'datetime',
        'enter_transfers' => 'boolean',
        'enter_from' => 'date:Y-m-d',
        'transfers_requested_from' => 'date:Y-m-d',
        'transfers_requested_to' => 'date:Y-m-d',
        'transfers_requested_at' => 'datetime',
        'transfers_pulled_at' => 'datetime',
        'status_map' => 'array',
        'last_sync_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'api_token' => EncryptedLegacyString::class,
        'portal_password' => EncryptedLegacyString::class,
        'webhook_secret' => EncryptedLegacyString::class,
    ];

    /** The token must never reach the client, whatever route returns a config. */
    protected $hidden = ['api_token', 'portal_password'];

    public function baseUrl(): string
    {
        return rtrim($this->base_url ?: (self::BASE_URLS[$this->environment] ?? self::BASE_URLS[self::ENV_PRODUCTION]), '/');
    }

    public function ordersPath(): string
    {
        return '/'.ltrim($this->orders_path ?: 'api/v1/order', '/');
    }

    protected static function booted(): void
    {
        // Every config gets a callback secret up front, so the URL is ready to
        // hand to NCM without a separate "generate" step.
        // webhook_secret is encrypted at rest; a SHA-256 kept alongside is what
        // the callback route looks it up by. Set on every save so it stays in
        // step, and still minted up front so the URL is ready to hand to NCM.
        static::saving(function (self $config) {
            $config->webhook_secret ??= Str::random(48);
            $config->webhook_secret_hash = $config->webhook_secret
                ? hash('sha256', (string) $config->webhook_secret)
                : null;
        });
    }

    /**
     * Callback URL for NCM. The secret is part of the path because NCM sends no
     * signature or auth header, so the URL itself is the credential — treat it
     * like a password and rotate it if it leaks.
     */
    public function webhookUrl(): ?string
    {
        if (! $this->webhook_secret) {
            return null;
        }

        return url("/api/ncm/webhook/{$this->webhook_secret}");
    }

    /** Query parameter names for the orders date range. */
    public function ordersFromParam(): string
    {
        return trim((string) $this->orders_from_param) ?: 'from';
    }

    public function ordersToParam(): string
    {
        return trim((string) $this->orders_to_param) ?: 'to';
    }

    public function orderDetailPath(): string
    {
        return '/'.ltrim($this->order_detail_path ?: 'api/v1/order/get', '/');
    }

    public function statusesPath(): string
    {
        return '/'.ltrim($this->statuses_path ?: 'api/v1/order/status', '/');
    }

    /** Cheapest authenticated GET we know of — used for "Test connection". */
    public function branchesPath(): string
    {
        return '/'.ltrim($this->branches_path ?: 'api/v1/branchlist', '/');
    }

    /** @return array<string, string[]> */
    /**
     * Whether anything can actually move an order into the `released` bucket.
     *
     * Scraped order rows never carry a settlement status, so without a
     * settlement feed "COD pending release" is really "everything ever
     * delivered" and overstates the true figure by whatever NCM has already
     * paid out. Callers surface this rather than presenting the number as
     * reconciled.
     */
    public function hasReleaseFeed(): bool
    {
        return $this->webhook_last_received_at !== null;
    }

    public function statusMap(): array
    {
        $map = $this->status_map;

        return is_array($map) && $map !== [] ? $map : self::DEFAULT_STATUS_MAP;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function syncLogs(): HasMany
    {
        return $this->hasMany(NcmSyncLog::class, 'config_id');
    }
}
