<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A role somebody can hold inside one company.
 *
 * Distinct from the Spatie roles RoleProvisionService seeds: those carry
 * permission strings, these are what `company_users.role` stores and what the
 * Permissions screen offers. Only this table gates adding a user to a company.
 */
class CompanyRole extends Model
{
    /**
     * The roles every company starts with.
     *
     * These existed only because two 2026-04 migrations inserted them into the
     * companies alive at the time. Nothing seeded them afterwards, so every
     * company created since had none — and a company with no roles cannot have
     * a single user added to it, because the role field has nothing to offer
     * and the API validates against this list. That made "add a user" silently
     * impossible on every new company, vendor portals included.
     */
    public const SYSTEM_ROLES = [
        'company_admin' => 'Company Admin',
        'accountant' => 'Accountant',
        'hr_manager' => 'HR Manager',
        'viewer' => 'Viewer',
    ];

    protected $fillable = [
        'company_id',
        'key',
        'label',
        'is_system',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];

    /**
     * Give a company the standard roles. Idempotent, so it is safe on
     * re-provisioning and safe to run over every existing company.
     *
     * @return int roles actually created
     */
    public static function provisionSystemRoles(string $companyId): int
    {
        $created = 0;

        foreach (self::SYSTEM_ROLES as $key => $label) {
            $role = self::firstOrNew(['company_id' => $companyId, 'key' => $key]);

            if ($role->exists) {
                continue;
            }

            // A company that renamed a role keeps its label — only the absence
            // of the row is worth fixing.
            $role->fill(['label' => $label, 'is_system' => true])->save();
            $created++;
        }

        return $created;
    }
}
