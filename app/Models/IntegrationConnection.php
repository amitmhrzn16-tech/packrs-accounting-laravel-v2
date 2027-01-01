<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use App\Support\IntegrationModules;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One company's link to an outside system.
 *
 * @property string $inbound_secret
 * @property string|null $signing_secret
 * @property string|null $shop_token
 */
class IntegrationConnection extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        // When set, this connection speaks for a single vendor and may only
        // ever see that vendor's data. Null is a company-wide connection.
        'vendor_id',
        'name',
        'target_url',
        // Where the shop's own receiver listens. Blank derives it from
        // target_url — the shop's path is fixed, so asking twice only creates
        // a second thing to get wrong.
        'webhook_url',
        'inbound_secret',
        'signing_secret',
        // A staff token for the shop's own admin API, so we can read it rather
        // than wait to be told. Held here because it is one shop's credential,
        // the same way inbound_secret is one shop's key to us.
        'shop_token',
        'modules',
        'push_enabled',
        'pull_enabled',
        // Separate from pull_enabled, which drives the module sync against a
        // partner speaking our protocol. A shop speaks its own, and reading it
        // needs a credential the module sync never has.
        'shop_pull_enabled',
        // Which datasets to read. Null means all of them.
        'shop_pull_datasets',
        // Off until somebody turns it on: these write journals in another
        // company's books, which should never be a side effect of saving a URL.
        'webhook_enabled',
        'webhook_events',
        'is_active',
        'last_push_at',
        'last_pull_at',
        'last_shop_pull_at',
        'last_webhook_at',
        'created_by',
    ];

    protected $casts = [
        'modules' => 'array',
        'shop_pull_datasets' => 'array',
        'webhook_events' => 'array',
        'push_enabled' => 'boolean',
        'pull_enabled' => 'boolean',
        'shop_pull_enabled' => 'boolean',
        'webhook_enabled' => 'boolean',
        'is_active' => 'boolean',
        'last_push_at' => 'datetime',
        'last_pull_at' => 'datetime',
        'last_shop_pull_at' => 'datetime',
        'last_webhook_at' => 'datetime',
        'setup_token_expires_at' => 'datetime',
        'setup_claimed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'inbound_secret' => EncryptedLegacyString::class,
        'signing_secret' => EncryptedLegacyString::class,
        'shop_token' => EncryptedLegacyString::class,
    ];

    /**
     * The signing key never goes back over the API. It is shown exactly once,
     * in the response to the call that generated it, and is regenerated rather
     * than recovered — same reasoning as dms_password.
     */
    protected $hidden = ['signing_secret', 'setup_token', 'shop_token'];

    protected static function booted(): void
    {
        // inbound_secret is encrypted at rest, so it cannot be looked up by a
        // plain WHERE. Keep a deterministic SHA-256 of it for the lookup, set
        // here so every save (and the created default) keeps it in step.
        static::saving(function (IntegrationConnection $connection) {
            $connection->inbound_secret ??= self::newSecret();
            $connection->inbound_secret_hash = hash('sha256', (string) $connection->inbound_secret);
        });
    }

    /** 64 hex chars from a CSPRNG: this is the whole authentication for inbound. */
    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** The vendor this connection speaks for, when it is scoped to one. */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(IntegrationEvent::class, 'connection_id');
    }

    /** Modules that are both enabled here and known to be syncable. */
    public function syncableModules(): array
    {
        return array_values(array_filter(
            $this->modules ?? [],
            fn ($module) => is_string($module) && IntegrationModules::isSyncable($module)
        ));
    }

    public function handles(string $module): bool
    {
        return in_array($module, $this->syncableModules(), true);
    }

    /** Absolute URL for a module on the partner, e.g. https://partner/api/vendors */
    public function urlFor(string $module): ?string
    {
        $base = trim((string) $this->target_url);
        if ($base === '') {
            return null;
        }

        return rtrim($base, '/').'/'.$module;
    }

    /** The URL the partner posts to. Built from the app URL so it is copy-pasteable. */
    public function inboundUrl(): string
    {
        return rtrim((string) config('app.url'), '/')."/api/integrations/{$this->inbound_secret}/webhook";
    }

    /** How long a pairing link stays usable. */
    public const SETUP_TTL_HOURS = 24;

    /**
     * Mint a fresh pairing token, replacing any outstanding one.
     *
     * Replacing rather than adding is deliberate: two live links for the same
     * connection means two people believe they hold the one that counts.
     */
    public function issueSetupToken(): string
    {
        $token = self::newSecret();

        $this->forceFill([
            'setup_token' => $token,
            'setup_token_expires_at' => now()->addHours(self::SETUP_TTL_HOURS),
            'setup_claimed_at' => null,
            'setup_claimed_ip' => null,
        ])->save();

        return $token;
    }

    /** The URL the other system calls once to collect its credentials. */
    public function setupUrl(): ?string
    {
        return $this->setup_token
            ? rtrim((string) config('app.url'), '/')."/api/vendor-shop/claim/{$this->setup_token}"
            : null;
    }

    /**
     * Whether a pairing link is still good. Expired and already-claimed are
     * both dead, and the caller should not learn which — either way the answer
     * is "get a new link".
     */
    public function setupTokenIsUsable(): bool
    {
        return $this->setup_token !== null
            && $this->setup_claimed_at === null
            && $this->setup_token_expires_at !== null
            && $this->setup_token_expires_at->isFuture();
    }

    /**
     * Shown in the UI so somebody can tell two connections apart without
     * exposing the live secret in a list response.
     */
    public function maskedInboundSecret(): string
    {
        return Str::of($this->inbound_secret)->limit(8, '')->value().'…'.substr($this->inbound_secret, -4);
    }
}
