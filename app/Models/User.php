<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasUuids;

    protected $fillable = [
        'email', 'password_hash', 'name', 'role', 'slack_user_id',
    ];

    protected $hidden = ['password_hash'];

    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    public function companies()
    {
        return $this->belongsToMany(Company::class, 'company_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function companyUsers()
    {
        return $this->hasMany(CompanyUser::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'created_by_id');
    }

    public function chatMessages()
    {
        return $this->hasMany(ChatMessage::class, 'sender_id');
    }

    public function pin()
    {
        return $this->hasOne(UserPin::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'company_admin']);
    }

    public function hasCompanyAccess(string $companyId): bool
    {
        return $this->companyUsers()->where('company_id', $companyId)->exists();
    }

    public function companyRole(string $companyId): ?string
    {
        $cu = $this->companyUsers()->where('company_id', $companyId)->first();
        return $cu?->role;
    }
}
