<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncedTransaction;
use App\Models\DmsSyncLog;
use App\Models\User;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsDeliveryRecord;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The hourly `dms:sync` command. Re-running a date is idempotent, so hourly
 * runs keep the day current rather than only being right after midnight.
 */
class DmsScheduledSyncTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'dms-sched@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'DMS Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);

        config(['services.dms.live_sync' => true]);
    }

    private function config(array $overrides = []): DmsSyncConfig
    {
        return DmsSyncConfig::create(array_merge([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'packrs',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'branch_name' => 'HO',
            'sync_enabled' => true,
        ], $overrides));
    }

    private function fakeClient(array $records = []): void
    {
        $this->app->bind(DmsClient::class, fn () => new class($records) implements DmsClient
        {
            public function __construct(private array $records) {}

            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return $this->records;
            }
        });
    }

    public function test_command_syncs_enabled_companies(): void
    {
        $this->config();
        $this->fakeClient([
            new DmsDeliveryRecord(
                clientName: 'Acme', clientRef: 'P1', riderName: 'Ram', riderRef: null,
                packages: 1, codAmount: 500.0, date: '2026-07-27', branch: 'HO', status: 'Delivered',
            ),
        ]);

        $this->artisan('dms:sync', ['--date' => '2026-07-27'])->assertSuccessful();

        $log = DmsSyncLog::latest('started_at')->firstOrFail();
        $this->assertSame('scheduled', $log->sync_type);
        $this->assertSame('completed', $log->status);
        $this->assertDatabaseHas('dms_synced_transactions', [
            'company_id' => $this->company->id,
            'dms_amount' => 500.00,
        ]);
    }

    public function test_running_twice_does_not_double_record(): void
    {
        $this->config();
        $this->fakeClient([
            new DmsDeliveryRecord(
                clientName: 'Acme', clientRef: 'P1', riderName: 'Ram', riderRef: null,
                packages: 1, codAmount: 500.0, date: '2026-07-27', branch: 'HO', status: 'Delivered',
            ),
        ]);

        $this->artisan('dms:sync', ['--date' => '2026-07-27'])->assertSuccessful();
        $this->artisan('dms:sync', ['--date' => '2026-07-27'])->assertSuccessful();

        $this->assertSame(1, DmsSyncedTransaction::where('company_id', $this->company->id)->count());
    }

    /** sync_enabled off means the scheduler leaves that company alone. */
    public function test_disabled_company_is_skipped(): void
    {
        $this->config(['sync_enabled' => false]);
        $this->fakeClient([]);

        $this->artisan('dms:sync')->expectsOutputToContain('No companies')->assertSuccessful();
        $this->assertSame(0, DmsSyncLog::count());
    }

    /** A company with no password saved would just fail every hour. The column
     * is NOT NULL, so "unset" is an empty string. */
    public function test_company_without_a_credential_is_skipped(): void
    {
        $c = $this->config();
        DB::table('dms_sync_configs')
            ->where('id', $c->id)->update(['dms_password' => '']);
        $this->fakeClient([]);

        $this->artisan('dms:sync')->expectsOutputToContain('No companies')->assertSuccessful();
        $this->assertSame(0, DmsSyncLog::count());
    }

    public function test_kill_switch_stops_the_run(): void
    {
        config(['services.dms.live_sync' => false]);
        $this->config();
        $this->fakeClient([]);

        $this->artisan('dms:sync')->expectsOutputToContain('DMS live sync is off')->assertSuccessful();
        $this->assertSame(0, DmsSyncLog::count());
    }

    /** A DMS outage is a recorded failure and a non-zero exit, not an exception. */
    public function test_client_failure_is_recorded_and_exits_non_zero(): void
    {
        $this->config();
        $this->app->bind(DmsClient::class, fn () => new class implements DmsClient
        {
            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                throw new \RuntimeException('DMS login was rejected');
            }
        });

        $this->artisan('dms:sync', ['--date' => '2026-07-27'])->assertFailed();

        $log = DmsSyncLog::latest('started_at')->firstOrFail();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('rejected', $log->error_message);
    }

    public function test_days_option_syncs_a_back_window(): void
    {
        $this->config();
        $this->fakeClient([]);

        $this->artisan('dms:sync', ['--date' => '2026-07-27', '--days' => 3])->assertSuccessful();

        $dates = DmsSyncLog::pluck('sync_date')->map(fn ($d) => $d->toDateString())->sort()->values()->all();
        $this->assertSame(['2026-07-25', '2026-07-26', '2026-07-27'], $dates);
    }
}
