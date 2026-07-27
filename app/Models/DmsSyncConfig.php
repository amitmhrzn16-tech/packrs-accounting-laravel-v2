<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DmsSyncConfig extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'dms_base_url',
        'dms_login_path',
        'dms_fetch_path',
        'dms_username',
        'dms_password',
        'branch_id',
        'branch_name',
        'sync_enabled',
        'sync_frequency',
        'last_sync_at',
    ];

    protected $casts = [
        'sync_enabled' => 'boolean',
        'last_sync_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        // Was stored — and returned to the client — in plain text. Encrypted at
        // rest now; HttpDmsClient is the only thing that should read it back.
        // The legacy-tolerant cast keeps a pre-backfill row readable instead of
        // throwing, so code landing ahead of the migration can't break the page.
        'dms_password' => EncryptedLegacyString::class,
    ];

    /** Never serialise the credential, whatever route returns a config. */
    protected $hidden = ['dms_password'];

    public function loginPath(): string
    {
        return '/'.ltrim($this->dms_login_path ?: '/dmsadmin/login', '/');
    }

    public function fetchPath(): string
    {
        return '/'.ltrim($this->dms_fetch_path ?: '/dmsadmin/package/deliveries', '/');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function dmsSyncLogs(): HasMany
    {
        return $this->hasMany(DmsSyncLog::class, 'config_id');
    }
}
