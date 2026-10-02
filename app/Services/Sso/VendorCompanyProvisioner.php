<?php

namespace App\Services\Sso;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Support\Facades\DB;

/**
 * Ensures an SSO vendor login owns a company (named after the DMS vendor)
 * with membership + feature grants.
 *
 * Global users.role stays viewer — power is scoped via company_users, same as
 * VendorPortalService::grantAccess(). The company role comes from
 * config('sso.vendor_company_role').
 *
 * Existing memberships are left alone. New companies are created as plain
 * rows only (no CoA / role / fiscal-period seeding).
 */
class VendorCompanyProvisioner
{
    public function __construct(
        protected VendorPortalService $vendorPortals,
    ) {}

    /**
     * @param  array{id: string, name: string, email: string, phone: string, country_code: string, address: string, city: string, postal_code: string}  $vendor
     */
    public function ensureCompanyAdmin(User $user, array $vendor): Company
    {
        return DB::transaction(function () use ($user, $vendor) {
            $company = $this->resolveCompany($user, $vendor);
            $role = $this->vendorCompanyRole();

            // Same durable assignment as CompanyUserController::store/update:
            // membership role + company_user_modules grants.
            CompanyUser::updateOrCreate(
                ['company_id' => $company->id, 'user_id' => $user->id],
                ['role' => $role],
            );

            $this->vendorPortals->seedGrants($company, $user, $role);

            return $company;
        });
    }

    protected function vendorCompanyRole(): string
    {
        $role = trim((string) config('sso.vendor_company_role', 'company_admin'));

        return $role !== '' ? $role : 'company_admin';
    }

    /**
     * @param  array{id: string, name: string, email: string, phone: string, country_code: string, address: string, city: string, postal_code: string}  $vendor
     */
    protected function resolveCompany(User $user, array $vendor): Company
    {
        $byMembership = Company::query()
            ->where('name', $vendor['name'])
            ->whereHas('users', fn ($q) => $q->where('users.id', $user->id))
            ->first();
        if ($byMembership) {
            return $byMembership;
        }

        $byName = Company::query()->where('name', $vendor['name'])->first();
        if ($byName) {
            return $byName;
        }

        return $this->createCompany($user, $vendor);
    }

    /**
     * @param  array{id: string, name: string, email: string, phone: string, country_code: string, address: string, city: string, postal_code: string}  $vendor
     */
    protected function createCompany(User $user, array $vendor): Company
    {
        $currencyId = Currency::where('code', 'NPR')->value('id');
        $address = trim(implode(', ', array_filter([
            $vendor['address'],
            $vendor['city'],
            $vendor['postal_code'],
        ])));

        return Company::create([
            'name' => $vendor['name'],
            'legal_name' => $vendor['name'],
            'email' => $vendor['email'] !== '' ? $vendor['email'] : $user->email,
            'phone' => $vendor['phone'] !== '' ? $vendor['phone'] : $user->phone,
            'address' => $address !== '' ? $address : null,
            'base_currency_id' => $currencyId,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $user->id,
            'vendor_label' => 'Suppliers',
        ]);
    }
}
