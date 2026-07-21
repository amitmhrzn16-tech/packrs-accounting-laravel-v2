<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.dashboard_token' => 'test-token']);

        $this->company = Company::factory()->create();
        config(['app.dashboard_default_company_id' => $this->company->id]);
    }

    public function test_rejects_missing_token(): void
    {
        $this->getJson('/api/dashboard/snapshot')->assertStatus(401);
    }

    public function test_rejects_wrong_token(): void
    {
        $this->withHeader('Authorization', 'Bearer wrong')
            ->getJson('/api/dashboard/snapshot')
            ->assertStatus(401);
    }

    public function test_rejects_unknown_company(): void
    {
        config(['app.dashboard_default_company_id' => null]);
        $this->withHeader('Authorization', 'Bearer test-token')
            ->getJson('/api/dashboard/snapshot?company_id=999999')
            ->assertStatus(404);
    }

    public function test_returns_snapshot_envelope(): void
    {
        $this->withHeader('Authorization', 'Bearer test-token')
            ->getJson('/api/dashboard/snapshot')
            ->assertOk()
            ->assertJsonStructure([
                'health',
                'last_sync_at',
                'kpis' => [['label', 'value']],
                'open_tasks',
                'recent_activity',
                'report' => [
                    'period',
                    'currency',
                    'income' => ['total', 'sources'],
                    'cod_cashout' => ['pending', 'ready_to_settle', 'settled_mtd', 'recent_settlements'],
                    'contra_entries',
                    'pnl',
                    'invoices' => ['paid', 'outstanding', 'overdue'],
                    'expense_categories',
                    'hr' => [
                        'headcount',
                        'payroll_summary',
                        'by_department',
                        'recent_payruns',
                        'top_compensation',
                        'leave_balance',
                        'attendance',
                    ],
                ],
            ])
            ->assertJsonPath('health', fn ($v) => in_array($v, ['green', 'yellow', 'red'], true));
    }
}
