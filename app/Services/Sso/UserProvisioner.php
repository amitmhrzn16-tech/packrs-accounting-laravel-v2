<?php

namespace App\Services\Sso;

use App\Exceptions\SsoException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Finds or creates the local user from a validated DMS SSO profile.
 * Lookup order: email first, then phone.
 */
class UserProvisioner
{
    /**
     * @param  array{email: string, username: string, full_name: string, phone: string, country_code: string}  $profile
     */
    public function syncFromProfile(array $profile): User
    {
        $user = $this->findByEmail($profile['email'])
            ?? $this->findByPhone($profile['phone']);

        return $this->updateOrCreate(
            $user,
            $profile['email'],
            $profile['username'],
            $profile['full_name'],
            $profile['phone'],
        );
    }

    protected function findByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->first();
    }

    protected function findByPhone(string $phone): ?User
    {
        if ($phone === '') {
            return null;
        }

        return User::query()->where('phone', $phone)->first();
    }

    protected function updateOrCreate(
        ?User $user,
        string $email,
        string $username = '',
        string $fullName = '',
        string $phone = '',
    ): User {
        if ($user) {
            if ($user->isLocked()) {
                throw new SsoException('This account is temporarily locked.');
            }

            $dirty = false;

            if ($email !== '' && $user->email !== $email && ! $this->emailTakenByAnother($email, $user->id)) {
                $user->email = $email;
                $dirty = true;
            }

            if ($fullName !== '' && $user->name !== $fullName) {
                $user->name = $fullName;
                $dirty = true;
            }

            if ($phone !== '' && $user->phone !== $phone) {
                $user->phone = $phone;
                $dirty = true;
            }

            if ($dirty) {
                $user->save();
            }

            return $user;
        }

        return DB::transaction(function () use ($email, $username, $fullName, $phone) {
            $nameSeed = $fullName !== ''
                ? $fullName
                : ($username !== '' ? $username : Str::before($email, '@'));

            $role = $this->defaultRole();

            return User::create([
                'name' => $nameSeed,
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
                'password_hash' => Hash::make(Str::random(40)),
                'role' => $role,
                'password_changed_at' => now(),
            ]);
        });
    }

    protected function defaultRole(): string
    {
        $role = strtolower(trim((string) config('sso.default_role', 'viewer')));
        $allowed = ['super_admin', 'company_admin', 'accountant', 'viewer'];

        return in_array($role, $allowed, true) ? $role : 'viewer';
    }

    protected function emailTakenByAnother(string $email, string $userId): bool
    {
        return User::query()
            ->where('email', $email)
            ->where('id', '!=', $userId)
            ->exists();
    }
}
