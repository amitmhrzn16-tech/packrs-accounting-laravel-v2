<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BiometricDevice extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'name', 'token_hash', 'last_seen_at',
        'clock_drift_seconds', 'created_by', 'revoked_at',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'last_seen_at' => 'datetime',
        'revoked_at' => 'datetime',
        'clock_drift_seconds' => 'integer',
    ];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function users()
    {
        return $this->hasMany(BiometricUser::class, 'device_id');
    }

    public function punches()
    {
        return $this->hasMany(BiometricPunch::class, 'device_id');
    }
}
