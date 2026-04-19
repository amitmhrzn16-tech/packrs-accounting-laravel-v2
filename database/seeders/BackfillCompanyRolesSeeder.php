<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Services\RoleProvisionService;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class BackfillCompanyRolesSeeder extends Seeder
{
    public function __construct(private readonly RoleProvisionService $provisioner) {}

    public function run(): void
    {
        $legacyMap = [
            'company_admin' => 'Owner',
            'accountant' => 'Accountant',
            'viewer' => 'Viewer',
        ];

        Company::query()->chunk(100, function ($companies) use ($legacyMap) {
            foreach ($companies as $company) {
                $this->provisioner->provisionForCompany($company);

                setPermissionsTeamId($company->id);

                CompanyUser::query()
                    ->where('company_id', $company->id)
                    ->with('user')
                    ->chunk(100, function ($pivots) use ($company, $legacyMap) {
                        foreach ($pivots as $pivot) {
                            if (! $pivot->user) {
                                continue;
                            }
                            $roleName = $legacyMap[$pivot->role] ?? 'Viewer';
                            $role = Role::where('name', $roleName)
                                ->where('company_id', $company->id)
                                ->first();
                            if ($role) {
                                $pivot->user->syncRoles([$role]);
                            }
                        }
                    });
            }
        });
    }
}
