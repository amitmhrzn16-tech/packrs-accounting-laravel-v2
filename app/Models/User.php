<?php

namespace App\Models;

use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUuids, HasRoles, LogsAuditActivity, Notifiable, SoftDeletes;

    protected $fillable = [
        'email',
        'password_hash',
        'name',
        'phone',
        'role',
        'slack_user_id',
        'totp_secret',
        'totp_enabled_at',
        'password_changed_at',
        'failed_login_count',
        'locked_until',
        'must_change_password',
        'current_company_id',
        'last_login_at',
        'last_login_ip',
    ];

    protected $hidden = [
        'password_hash',
        'totp_secret',
    ];

    protected $casts = [
        'totp_secret' => 'encrypted',
        'totp_enabled_at' => 'datetime',
        'password_changed_at' => 'datetime',
        'locked_until' => 'datetime',
        'last_login_at' => 'datetime',
        'must_change_password' => 'boolean',
    ];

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

    public function currentCompany()
    {
        return $this->belongsTo(Company::class, 'current_company_id');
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

    public function sessions()
    {
        return $this->hasMany(UserSession::class);
    }

    public function loginHistory()
    {
        return $this->hasMany(LoginHistory::class);
    }

    public function twoFactorRecoveryCodes()
    {
        return $this->hasMany(TwoFactorRecoveryCode::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'company_admin']);
    }

    /**
     * Only super_admin, company_admin, and accountant can approve entries
     * (income, expense, daily cash, cod cashout).
     */
    public function canApprove(): bool
    {
        return in_array($this->role, ['super_admin', 'company_admin', 'accountant']);
    }

    /**
     * Advances require admin sign-off — only super_admin and company_admin.
     */
    public function canApproveAdvances(): bool
    {
        return in_array($this->role, ['super_admin', 'company_admin']);
    }

    public function hasCompanyAccess(string $companyId): bool
    {
        return $this->companyUsers()->where('company_id', $companyId)->exists();
    }

    /**
     * Does this user have a specific per-module action granted for a company?
     * super_admin bypasses all checks; other users must (a) have a matching
     * row in company_user_modules AND (b) the action must be allowed by their
     * company role's cap (CompanyFeature::ROLE_ACTIONS).
     *
     * The role cap is the source of truth — a viewer never authorizes 'edit'
     * even if a stale row from the 2026_04_28_000006 backfill migration says
     * otherwise. Without this, route middleware (`feature:staff,edit` etc.)
     * would let viewers through.
     *
     * Module keys line up with App\Support\CompanyFeature::GRANTABLE
     * ('income', 'expenses', 'staff', 'salary', ...). Actions are the values
     * in CompanyFeature::ACTIONS ('view', 'add', 'edit', 'delete', ...).
     */
    public function hasFeatureAccess(string $companyId, string $moduleKey, string $action = 'view'): bool
    {
        if ($this->role === 'super_admin') {
            return true;
        }

        $cu = $this->companyUsers()->where('company_id', $companyId)->first();
        if (! $cu) {
            return false;
        }
        if (! in_array($action, \App\Support\CompanyFeature::actionsForRole($cu->role), true)) {
            return false;
        }

        return CompanyUserModule::where('company_id', $companyId)
            ->where('user_id', $this->id)
            ->where('module_key', $moduleKey)
            ->where('action', $action)
            ->exists();
    }

    public function companyRole(string $companyId): ?string
    {
        $cu = $this->companyUsers()->where('company_id', $companyId)->first();
        return $cu?->role;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->totp_enabled_at !== null;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
