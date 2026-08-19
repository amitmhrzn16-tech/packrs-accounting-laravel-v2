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
 */
class IntegrationConnection extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'name',
        'target_url',
        'inbound_secret',
        'signing_secret',
        'modules',
        'push_enabled',
        'pull_enabled',
        'is_active',
        'last_push_at',
        'last_pull_at',
        'created_by',
    ];

    protected $casts = [
        'modules' => 'array',
        'push_enabled' => 'boolean',
        'pull_enabled' => 'boolean',
        'is_active' => 'boolean',
        'last_push_at' => 'datetime',
        'last_pull_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'signing_secret' => EncryptedLegacyString::class,
    ];

    /**
     * The signing key never goes back over the API. It is shown exactly once,
     * in the response to the call that generated it, and is regenerated rather
     * than recovered — same reasoning as dms_password.
     */
    protected $hidden = ['signing_secret'];

    protected static function booted(): void
    {
        static::creating(function (IntegrationConnection $connection) {
            $connection->inbound_secret ??= self::newSecret();
        });
    }

    /** 64 hex chars from a CSPRNG: this is the whole authentication for inbound. */
    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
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

    /**
     * Shown in the UI so somebody can tell two connections apart without
     * exposing the live secret in a list response.
     */
    public function maskedInboundSecret(): string
    {
        return Str::of($this->inbound_secret)->limit(8, '')->value().'…'.substr($this->inbound_secret, -4);
    }
}
