<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncLog;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A failed DMS sync says why, where somebody can read it.
 *
 * Reported as being unable to sync, with no reason to go on — and the reason
 * was there all along. dms_sync_logs stores it in `error_message`, the sync
 * records it on every failure, and the endpoint returns it. What the page did
 * was read `message`, a column the table does not have, so every row showed a
 * dash; `records_processed`, which it also does not have, so every row showed
 * zero; and `created_at`, which the table has no timestamps for, so every date
 * was broken. The only place the reason ever appeared was a toast at the moment
 * the button was pressed.
 *
 * So a sync could fail hourly for a week and the page would never say why. The
 * fix is on the screen; these tests pin the contract it reads.
 */
class DmsSyncLogReportsWhyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private DmsSyncConfig $config;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'dms-why@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'dms_sync'],
            ['enabled' => true],
        );

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.packrscourier.com.np',
            'dms_username' => 'packrs',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'branch_name' => 'Head Office',
            'sync_enabled' => true,
        ]);
    }

    /**
     * The reason survives the request and the endpoint serves it.
     *
     * Named `error_message`, which is the whole point: the page was reading
     * `message` and getting nothing.
     */
    public function test_a_failed_run_serves_its_reason_as_error_message(): void
    {
        Http::fake([
            '*' => Http::response('<html><body>Imunify360 — your IP has been blocked</body></html>', 403),
        ]);

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/run", ['date' => '2026-09-10'])
            ->assertOk();

        $log = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/logs")
            ->assertOk()
            ->json('data.0');

        $this->assertSame('failed', $log['status']);
        $this->assertNotEmpty($log['error_message']);
        // And the field the page used to read does not exist, which is why it
        // showed a dash for every row including the failures.
        $this->assertArrayNotHasKey('message', $log);
        $this->assertArrayNotHasKey('records_processed', $log);
    }

    /**
     * The log carries times under their real names.
     *
     * dms_sync_logs has started_at and completed_at and no timestamps(), so
     * `created_at` was always undefined and every date on the page was broken.
     */
    public function test_the_log_carries_started_and_completed_rather_than_created_at(): void
    {
        DmsSyncLog::create([
            'config_id' => $this->config->id,
            'sync_type' => 'manual',
            'status' => 'failed',
            'sync_date' => '2026-09-10',
            'error_message' => 'DMS session was rejected — check the credentials.',
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);

        $log = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/logs")
            ->assertOk()
            ->json('data.0');

        $this->assertNotEmpty($log['started_at']);
        $this->assertNotEmpty($log['completed_at']);
        $this->assertArrayNotHasKey('created_at', $log);
    }

    /** A successful run is 'completed', not 'success'. */
    public function test_a_successful_run_is_recorded_as_completed(): void
    {
        DmsSyncLog::create([
            'config_id' => $this->config->id,
            'sync_type' => 'manual',
            'status' => 'completed',
            'sync_date' => '2026-09-10',
            'package_count' => 42,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $log = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/logs")
            ->assertOk()
            ->json('data.0');

        // The badge checked for 'success', which nothing ever writes.
        $this->assertSame('completed', $log['status']);
        $this->assertSame(42, $log['package_count']);
    }

    /** The counts the page shows are the ones the sync writes. */
    public function test_the_counts_are_served_under_the_names_the_sync_writes(): void
    {
        DmsSyncLog::create([
            'config_id' => $this->config->id,
            'sync_type' => 'manual',
            'status' => 'completed',
            'sync_date' => '2026-09-10',
            'package_count' => 42,
            'vendor_count' => 3,
            'posted_count' => 7,
            'matched_count' => 5,
            'new_count' => 2,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $log = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/logs")
            ->assertOk()
            ->json('data.0');

        foreach (['package_count' => 42, 'vendor_count' => 3, 'posted_count' => 7,
            'matched_count' => 5, 'new_count' => 2] as $field => $expected) {
            $this->assertSame($expected, $log[$field], "{$field} is not served");
        }
    }

    /** The three pre-flight refusals each name their own cause. */
    public function test_a_missing_password_is_refused_with_its_reason(): void
    {
        $this->config->forceFill(['dms_password' => null])->save();

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/run")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'DMS password is not set. Save the credentials before running a sync.']);
    }

    public function test_live_sync_switched_off_says_which_setting(): void
    {
        config(['services.dms.live_sync' => false]);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/run")
            ->assertStatus(422);

        $this->assertStringContainsString('DMS_LIVE_SYNC_ENABLED', (string) $res->json('message'));
    }
}
