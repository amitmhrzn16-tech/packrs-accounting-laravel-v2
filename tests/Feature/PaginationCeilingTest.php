<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Complaint;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A listing stays a listing however large `per_page` is asked to be.
 *
 * Most endpoints validate `per_page` through a FormRequest with an explicit
 * ceiling. A handful read it straight off the query string, where
 * `?per_page=1000000` turns one cheap request into "select the table and
 * hydrate every row" — the kind of thing that needs no credentials beyond a
 * login and no cleverness at all.
 */
class PaginationCeilingTest extends TestCase
{
    use RefreshDatabase;

    private Staff $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $company = Company::create([
            'name' => 'Paging Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $admin->id,
        ]);

        CompanyUser::create([
            'company_id' => $company->id,
            'user_id' => $admin->id,
            'role' => 'company_admin',
        ]);

        $this->rider = Staff::create([
            'company_id' => $company->id,
            'name' => 'Ravi Rider',
            'phone' => '9812345678',
            'position' => 'rider',
            'is_active' => true,
            'can_login' => true,
            'password' => 'RiderPass!234',
            'created_by' => $admin->id,
        ]);

        Complaint::create([
            'company_id' => $company->id,
            'staff_id' => $this->rider->id,
            'subject' => 'Bike trouble',
            'body' => 'The chain keeps slipping.',
            'status' => 'open',
        ]);
    }

    public function test_an_enormous_per_page_is_capped(): void
    {
        $this->actingAs($this->rider, 'staff')
            ->getJson('/api/rider/complaints?per_page=1000000')
            ->assertOk()
            ->assertJsonPath('per_page', 200);
    }

    public function test_a_reasonable_per_page_is_honoured(): void
    {
        $this->actingAs($this->rider, 'staff')
            ->getJson('/api/rider/complaints?per_page=5')
            ->assertOk()
            ->assertJsonPath('per_page', 5);
    }

    public function test_nonsense_falls_back_to_the_default_rather_than_paginating_by_zero(): void
    {
        foreach (['abc', '0', '-10'] as $value) {
            $this->actingAs($this->rider, 'staff')
                ->getJson("/api/rider/complaints?per_page={$value}")
                ->assertOk()
                ->assertJsonPath('per_page', $value === 'abc' ? 20 : 1);
        }
    }
}
