<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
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

    public function test_route_middleware_denies_viewer_with_stale_edit_grant(): void
    {
        // The 2026_04_28_000006 backfill migration left every existing member
        // with edit/delete/approve rows in company_user_modules. That is the
        // condition where the user originally reported "viewer still has edit
        // access" — middleware was authorizing on raw rows.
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

        // Enable payroll so the module-enabled gate passes — otherwise the
        // request would 404 before the feature middleware ever fires.
        CompanyModule::create([
            'company_id' => $this->company->id,
            'module_key' => 'payroll',
            'enabled' => true,
            'enabled_at' => now(),
        ]);

        $this->actingAs($this->member);

        // PUT /api/companies/{id}/staff/{id} is gated by feature:staff,edit.
        // We use a non-existent staff id intentionally — the middleware runs
        // before the controller, so an authorized viewer would 404 (not
        // found) and an unauthorized viewer must 403. We assert 403.
        $this->putJson(
            "/api/companies/{$this->company->id}/staff/00000000-0000-0000-0000-000000000000",
            ['name' => 'X']
        )->assertStatus(403);
    }

    public function test_route_middleware_denies_viewer_with_stale_delete_grant(): void
    {
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->member->id,
            'role' => 'viewer',
        ]);
        foreach (['view', 'delete'] as $a) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $this->member->id,
                'module_key' => 'staff',
                'action' => $a,
                'granted_by' => null,
            ]);
        }
        CompanyModule::create([
            'company_id' => $this->company->id,
            'module_key' => 'payroll',
            'enabled' => true,
            'enabled_at' => now(),
        ]);

        $this->actingAs($this->member);

        $this->deleteJson(
            "/api/companies/{$this->company->id}/staff/00000000-0000-0000-0000-000000000000"
        )->assertStatus(403);
    }

    public function test_route_middleware_allows_viewer_view_action(): void
    {
        // Sanity check — the role cap must not block actions the role *is*
        // allowed to take, so a viewer can still GET /staff.
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->member->id,
            'role' => 'viewer',
        ]);
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $this->member->id,
            'module_key' => 'staff',
            'action' => 'view',
            'granted_by' => null,
        ]);
        CompanyModule::create([
            'company_id' => $this->company->id,
            'module_key' => 'payroll',
            'enabled' => true,
            'enabled_at' => now(),
        ]);

        $this->actingAs($this->member);

        $this->getJson("/api/companies/{$this->company->id}/staff")->assertOk();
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

    public function test_viewer_blocked_from_routes_without_feature_middleware(): void
    {
        // Transactions, comments, accounts, etc. don't declare `feature:X,Y`
        // middleware on every write — the role.cap safety net is what blocks
        // viewers there. Use the transaction store endpoint to prove it.
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->member->id,
            'role' => 'viewer',
        ]);

        $this->actingAs($this->member);

        $this->postJson(
            "/api/companies/{$this->company->id}/transactions",
            ['amount' => 100, 'type' => 'expense']
        )->assertStatus(403);
    }

    public function test_viewer_blocked_from_posting_comments(): void
    {
        // Comments POST has no feature: gate either; role.cap must block.
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->member->id,
            'role' => 'viewer',
        ]);

        $this->actingAs($this->member);

        $this->postJson(
            "/api/companies/{$this->company->id}/transactions/00000000-0000-0000-0000-000000000000/comments",
            ['comment' => 'nope']
        )->assertStatus(403);
    }
}
