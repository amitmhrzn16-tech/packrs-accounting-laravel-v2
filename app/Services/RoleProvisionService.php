<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class RoleProvisionService
{
    /**
     * Ensure every role defined in PermissionCatalog::defaultRoles() exists
     * for the given company and carries its default permissions.
     */
    public function provisionForCompany(Company $company): void
    {
        $roles = PermissionCatalog::defaultRoles();

        DB::transaction(function () use ($company, $roles) {
            setPermissionsTeamId($company->id);

            foreach ($roles as $name => $permissions) {
                /** @var Role $role */
                $role = Role::findOrCreate($name, 'web');
                $role->company_id = $company->id;
                $role->save();

                $role->syncPermissions($permissions);
            }
        });
    }
}
