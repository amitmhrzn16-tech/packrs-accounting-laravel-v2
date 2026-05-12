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

class CompanyUserModuleCleanupTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $viewer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $superAdmin = User::create([
            'name' => 'Super',
            'email' => 'super@cleanup.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $this->viewer = User::create([
            'name' => 'Viewer Member',
            'email' => 'viewer@cleanup.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);

        $this->admin = User::create([
            'name' => 'Admin Member',
            'email' => 'admin@cleanup.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Cleanup Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $superAdmin->id,
        ]);

        foreach ([
            ['key' => 'company_admin', 'label' => 'Company Admin'],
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

    /**
     * Mimics the state left by 2026_04_28_000006: every member got all 6
     * actions regardless of role. Verifies the cleanup migration prunes the
     * disallowed actions for a viewer while leaving a company_admin untouched.
     */
    public function test_migration_prunes_overgrants_for_viewer_and_leaves_admin_intact(): void
    {
        // --- Seed stale data (as if 2026_04_28_000006 ran on these members) ---

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id'    => $this->viewer->id,
            'role'       => 'viewer',
        ]);

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id'    => $this->admin->id,
            'role'       => 'company_admin',
        ]);

        foreach (['view', 'add', 'edit', 'delete', 'approve', 'comments'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id'    => $this->viewer->id,
                'module_key' => 'staff',
                'action'     => $action,
                'granted_by' => null,
            ]);
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id'    => $this->admin->id,
                'module_key' => 'staff',
                'action'     => $action,
                'granted_by' => null,
            ]);
        }

        // --- Run the cleanup migration directly ---
        // RefreshDatabase already applied all migrations against an empty DB,
        // so we invoke up() directly to prune the data we just inserted.
        $migration = require database_path(
            'migrations/2026_05_12_000001_prune_overgrant_company_user_modules.php'
        );
        $migration->up();

        // --- Assert viewer: only 'view' survives ---
        $viewerActions = CompanyUserModule::where('company_id', $this->company->id)
            ->where('user_id', $this->viewer->id)
            ->where('module_key', 'staff')
            ->pluck('action')
            ->all();

        $this->assertSame(['view'], $viewerActions,
            'viewer should have exactly ["view"] after cleanup; stale edit/delete/etc. must be removed');

        // --- Assert company_admin: all 6 actions survive ---
        $adminActions = CompanyUserModule::where('company_id', $this->company->id)
            ->where('user_id', $this->admin->id)
            ->where('module_key', 'staff')
            ->orderBy('action')
            ->pluck('action')
            ->all();

        $this->assertSame(
            ['add', 'approve', 'comments', 'delete', 'edit', 'view'],
            $adminActions,
            'company_admin must keep all 6 actions — none should be pruned',
        );
    }
}
