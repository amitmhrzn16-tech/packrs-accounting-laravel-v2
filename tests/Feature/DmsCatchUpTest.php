<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncedTransaction;
use App\Models\DmsSyncLog;
use App\Models\DmsVendorAccount;
use App\Models\DmsVendorLedgerEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\DmsPackageSyncService;
use App\Services\Dms\DmsVendorClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * `dms:catch-up`: past days the hourly sync missed, read again. A trial saves
 * nothing; a write saves parcels and vendor COD, and never touches the books.
 */
class DmsCatchUpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private DmsSyncConfig $config;

    private string $date = '2026-12-04';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Carbon::setTestNow('2026-12-22 16:40:00');
        config(['services.dms.live_sync' => true]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'dms-catch-up@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Courier Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);
        // Posting and cashout drafts both on, so a catch-up that obeyed them
        // would show up here.
        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret',
            'branch_id' => '1', 'branch_name' => 'Head Office',
            'sync_enabled' => true,
            'post_transactions' => true,
            'sync_cod_cashouts' => true,
        ]);
        DmsVendorAccount::create([
            'company_id' => $this->company->id, 'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1', 'vendor_name' => 'Girliyapa',
            'commission_rate' => 0.05, 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function package(string $number, array $overrides = []): DmsPackageRecord
    {
        return new DmsPackageRecord(...array_merge([
            'packageNumber' => $number,
            'vendorName' => 'Girliyapa',
            'status' => 'Delivered',
            'codAmount' => 1000.0,
            'createdDate' => '2026-12-03',
            'deliveryDate' => $this->date,
        ], $overrides));
    }

    /** @param DmsPackageRecord[] $packages */
    private function dmsHas(array $packages, bool $down = false): void
    {
        $this->app->instance(DmsClient::class, new class($packages, $down) implements DmsVendorClient
        {
            public function __construct(private array $packages, private bool $down) {}

            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                if ($this->down) {
                    throw new \RuntimeException('DMS is down');
                }

                return $this->packages;
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return [];
            }
        });
    }

    /** The day as the last good morning run left it: one parcel. */
    private function storedInTheMorning(int $parcels = 1, float $cod = 1000.0): void
    {
        DmsVendorLedgerEntry::create([
            'company_id' => $this->company->id, 'vendor_name' => 'Girliyapa',
            'date' => $this->date, 'entry_type' => DmsVendorLedgerEntry::TYPE_COD_COLLECTED,
            'amount' => $cod, 'package_count' => $parcels, 'source' => 'dms_sync',
            'dedupe_key' => "dms_sync:{$this->date}:old",
        ]);
    }

    private function collected(): float
    {
        return (float) DmsVendorLedgerEntry::where('company_id', $this->company->id)
            ->where('entry_type', DmsVendorLedgerEntry::TYPE_COD_COLLECTED)->sum('amount');
    }

    private function wholeDay(): array
    {
        return [
            $this->package('P1'),
            $this->package('P2', ['status' => 'Verified', 'codAmount' => 2000.0]),
            $this->package('P3', ['status' => 'Invoiced # 24638', 'codAmount' => 3000.0]),
            // Booked that day and still out: no COD yet.
            $this->package('P4', ['status' => 'Postponed', 'codAmount' => 9000.0, 'deliveryDate' => null]),
        ];
    }

    public function test_a_trial_lists_the_gap_and_saves_nothing(): void
    {
        $this->storedInTheMorning();
        $this->dmsHas($this->wholeDay());

        $this->artisan('dms:catch-up', ['--dates' => $this->date, '--no-wait' => true])
            ->expectsOutputToContain('stored 1 parcels, Rs 1,000.00; DMS 3 parcels, Rs 6,000.00; would add')
            ->expectsOutputToContain('Would add 2 parcels and Rs 5,000.00 of vendor COD over 1 day(s)')
            ->assertSuccessful();

        $this->assertSame(1000.0, $this->collected());
        $this->assertSame(0, DmsPackage::where('company_id', $this->company->id)->count());
    }

    public function test_a_write_saves_the_day_and_leaves_the_books_alone(): void
    {
        $this->storedInTheMorning();
        $this->dmsHas($this->wholeDay());

        $this->artisan('dms:catch-up', ['--dates' => $this->date, '--write' => true, '--no-wait' => true])
            ->expectsOutputToContain('saved')
            ->assertSuccessful();

        $this->assertSame(6000.0, $this->collected());
        $this->assertSame(4, DmsPackage::where('company_id', $this->company->id)->count());
        $this->assertSame(3, DmsPackage::where('company_id', $this->company->id)->delivered()->count());

        $this->assertSame(0, Transaction::withoutGlobalScopes()->count());
        $this->assertSame(0, CodCashout::withoutGlobalScopes()->count());
        $this->assertSame(0, DmsSyncedTransaction::count());
        $this->assertSame(0, DmsSyncLog::count());
    }

    public function test_running_it_twice_changes_nothing_the_second_time(): void
    {
        $this->dmsHas($this->wholeDay());
        $write = ['--dates' => $this->date, '--write' => true, '--no-wait' => true];

        $this->artisan('dms:catch-up', $write)->assertSuccessful();
        $entries = DmsVendorLedgerEntry::pluck('id')->sort()->values()->all();

        $this->artisan('dms:catch-up', $write)
            ->expectsOutputToContain('DMS 3 parcels, Rs 6,000.00; same')
            ->assertSuccessful();

        $this->assertSame(6000.0, $this->collected());
        $this->assertSame($entries, DmsVendorLedgerEntry::pluck('id')->sort()->values()->all());
    }

    /** A catch-up adds what was missed. A lower figure is a person's question. */
    public function test_a_day_that_would_go_down_is_left_alone(): void
    {
        $this->storedInTheMorning(5, 9000.0);
        $this->dmsHas($this->wholeDay());

        $this->artisan('dms:catch-up', ['--dates' => $this->date, '--write' => true, '--no-wait' => true])
            ->expectsOutputToContain('lower in the DMS, left alone')
            ->assertSuccessful();

        $this->assertSame(9000.0, $this->collected());
        $this->assertSame(0, DmsPackage::where('company_id', $this->company->id)->count());
    }

    /** A past day's rider came from the rider sync, which will not run for it again. */
    public function test_a_stored_rider_is_kept(): void
    {
        DmsPackage::create([
            'company_id' => $this->company->id, 'package_number' => 'P1',
            'vendor_name' => 'Girliyapa', 'status' => 'Delivered', 'rider_name' => 'Ram Bahadur',
        ]);
        $this->dmsHas($this->wholeDay());

        $this->artisan('dms:catch-up', ['--dates' => $this->date, '--write' => true, '--no-wait' => true])
            ->assertSuccessful();

        $row = DmsPackage::where('package_number', 'P1')->sole();
        $this->assertSame('Ram Bahadur', $row->rider_name);
        $this->assertSame($this->date, $row->delivery_date?->toDateString());
    }

    public function test_today_and_a_day_that_does_not_exist_are_refused(): void
    {
        $this->dmsHas($this->wholeDay());

        foreach (['2026-12-22', '2026-02-30', 'yesterday', ''] as $dates) {
            $this->artisan('dms:catch-up', ['--dates' => $dates, '--write' => true, '--no-wait' => true])
                ->assertFailed();
        }

        $this->assertSame(0, DmsPackage::where('company_id', $this->company->id)->count());
    }

    public function test_it_stops_when_the_dms_is_down(): void
    {
        $this->storedInTheMorning();
        $this->dmsHas([], down: true);

        $this->artisan('dms:catch-up', [
            '--dates' => '2026-12-01,2026-12-02,2026-12-03,2026-12-04', '--write' => true, '--no-wait' => true,
        ])->expectsOutputToContain('Stopped: the DMS failed 3 days in a row.')->assertFailed();

        $this->assertSame(1000.0, $this->collected());
    }

    /**
     * The half-hourly refresh reads a range, which does not say when a parcel
     * was delivered. It must not wipe the date the day's own sync stored.
     */
    public function test_the_open_parcel_refresh_keeps_a_delivery_date(): void
    {
        $this->dmsHas([$this->package('P1')]);
        $service = fn () => new DmsPackageSyncService($this->app->make(DmsClient::class));
        $service()->refreshOpen($this->config, $this->date, $this->date);

        $this->dmsHas([$this->package('P1', ['deliveryDate' => null])]);
        $service()->refreshOpen($this->config, '2026-11-22', '2026-12-22');
        $this->assertSame($this->date, DmsPackage::where('package_number', 'P1')->sole()->delivery_date?->toDateString());

        // Back on the road, it was not delivered after all.
        $this->dmsHas([$this->package('P1', ['status' => 'In Transit', 'deliveryDate' => null])]);
        $service()->refreshOpen($this->config, '2026-11-22', '2026-12-22');
        $this->assertNull(DmsPackage::where('package_number', 'P1')->sole()->delivery_date);
    }
}
