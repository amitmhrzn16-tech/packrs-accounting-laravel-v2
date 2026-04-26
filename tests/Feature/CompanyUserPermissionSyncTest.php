<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regression tests for the bug "permission not synced — users are getting
 * other permissions even though only view access is provided".
 */
class CompanyUserPermissionSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $member;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->superAdmin = User::create([
            'name' => 'Super',
            'email' => 'super@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $this->member = User::create([
            'name' => 'Member',
            'email' => 'member@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Permissions Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->superAdmin->id,
        ]);

        // System roles aren't auto-seeded for new companies — the migration
        // only backfills existing ones. Seed them here so the controller's
        // role-validation has something to match.
        foreach ([
            ['key' => 'company_admin', 'label' => 'Company Admin'],
            ['key' => 'accountant',    'label' => 'Accountant'],
            ['key' => 'viewer',        'label' => 'Viewer'],
        ] as $r) {
            CompanyRole::create([
                'company_id' => $this->company->id,
                'key' => $r['key'],
                'label' => $r['label'],
                'is_system' => true,
            ]);
        }
    }

    public function test_viewer_role_cannot_be_granted_edit_or_delete(): void
    {
        $this->actingAs($this->superAdmin);

        $resp = $this->postJson("/api/companies/{$this->company->id}/company-users", [
            'user_id' => $this->member->id,
            'role' => 'viewer',
            'modules' => [
                // Frontend (or hand-crafted client) tries to grant a viewer
                // every action — backend must clamp to view only.
                'staff' => ['view', 'add', 'edit', 'delete', 'approve', 'comments'],
                'salary' => ['view', 'edit'],
            ],
        ]);
        $resp->assertCreated();

        $grants = CompanyUserModule::where('company_id', $this->company->id)
            ->where('user_id', $this->member->id)
            ->get();

        // Every persisted action must be 'view' for a viewer role.
        $this->assertGreaterThan(0, $grants->count());
        foreach ($grants as $g) {
            $this->assertSame('view', $g->action,
                "viewer role got '{$g->action}' on {$g->module_key}");
        }

        // Specifically: staff must keep 'view' but drop the rest.
        $staff = $grants->where('module_key', 'staff')->pluck('action')->all();
        $this->assertSame(['view'], $staff);
    }

    public function test_accountant_role_drops_delete_and_approve(): void
    {
        $this->actingAs($this->superAdmin);

        $this->postJson("/api/companies/{$this->company->id}/company-users", [
            'user_id' => $this->member->id,
            'role' => 'accountant',
            'modules' => [
                'expenses' => ['view', 'add', 'edit', 'delete', 'approve', 'comments'],
            ],
        ])->assertCreated();

        $actions = CompanyUserModule::where('company_id', $this->company->id)
            ->where('user_id', $this->member->id)
            ->where('module_key', 'expenses')
            ->pluck('action')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['add', 'comments', 'edit', 'view'], $actions);
    }

    public function test_company_admin_keeps_all_actions(): void
    {
        $this->actingAs($this->superAdmin);

        $this->postJson("/api/companies/{$this->company->id}/company-users", [
            'user_id' => $this->member->id,
            'role' => 'company_admin',
            'modules' => [
                'expenses' => ['view', 'add', 'edit', 'delete', 'approve', 'comments'],
            ],
        ])->assertCreated();

        $actions = CompanyUserModule::where('company_id', $this->company->id)
            ->where('user_id', $this->member->id)
            ->where('module_key', 'expenses')
            ->pluck('action')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            ['add', 'approve', 'comments', 'delete', 'edit', 'view'],
            $actions,
        );
    }

    public function test_update_to_viewer_strips_disallowed_actions(): void
    {
        $this->actingAs($this->superAdmin);

        // Start as company_admin with full access.
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->member->id,
            'role' => 'company_admin',
        ]);
        foreach (['view', 'add', 'edit', 'delete', 'approve', 'comments'] as $a) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $this->member->id,
                'module_key' => 'staff',
                'action' => $a,
                'granted_by' => $this->superAdmin->id,
            ]);
        }

        // Demote to viewer with the *same* module payload — backend should
        // clamp and only persist 'view'.
        $this->putJson(
            "/api/companies/{$this->company->id}/company-users/{$this->member->id}",
            [
                'role' => 'viewer',
                'modules' => [
                    'staff' => ['view', 'add', 'edit', 'delete', 'approve', 'comments'],
                ],
            ]
        )->assertOk();

        $remaining = CompanyUserModule::where('company_id', $this->company->id)
            ->where('user_id', $this->member->id)
            ->pluck('action')
            ->all();

        $this->assertSame(['view'], $remaining);
    }

    public function test_my_features_clamps_legacy_overgrants_for_viewer(): void
    {
        // Simulate the state left by the 2026_04_28_000006 seed migration:
        // every existing member got every action on every module. After
        // demoting that user to "viewer", reads via /my-features must still
        // honor the role even if the underlying rows are stale.
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->member->id,
            'role' => 'viewer',
        ]);
        foreach (['view', 'add', 'edit', 'delete', 'approve', 'comments'] as $a) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $this->member->id,
                'module_key' => 'staff',
                'action' => $a,
                'granted_by' => null,
            ]);
        }

        $this->actingAs($this->member);

        $resp = $this->getJson("/api/companies/{$this->company->id}/my-features")
            ->assertOk();

        $staff = $resp->json('modules.staff');
        $this->assertIsArray($staff);
        $this->assertSame(['view'], $staff,
            'viewer must only see view, even when DB has stale over-grants');
    }
}
