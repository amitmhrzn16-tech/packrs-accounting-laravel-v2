<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncedTransaction;
use App\Models\Staff;
use App\Models\User;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsDeliveryRecord;
use App\Services\Dms\DmsSyncService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DmsSyncReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $date = '2026-07-27';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'a@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'DMS Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
    }

    private function rider(string $name): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name,
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function collection(Staff $s, float $cash, float $fonepay = 0): void
    {
        DailyCollection::create([
            'company_id' => $this->company->id, 'staff_id' => $s->id,
            'date' => $this->date, 'cash_in' => $cash, 'fonepay_in' => $fonepay, 'status' => 'pending',
        ]);
    }

    /** Bind a fake DMS client returning the given records. */
    private function fakeDms(array $records): void
    {
        $this->app->instance(DmsClient::class, new class($records) implements DmsClient
        {
            public function __construct(private array $records) {}

            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return $this->records;
            }
        });
    }

    public function test_reconciles_dms_cod_against_rider_daily_collections(): void
    {
        $ravi = $this->rider('Ravi');   // matched: DMS 1000 vs submitted 1000
        $sita = $this->rider('Sita');   // short:   DMS 500  vs submitted 300
        // "Hari" has DMS rows but no daily collection -> unmatched.

        $this->collection($ravi, 600, 400); // 1000 total
        $this->collection($sita, 300);

        $this->fakeDms([
            new DmsDeliveryRecord('Client A', 'c1', 'Ravi', 'r1', 3, 600, $this->date),
            new DmsDeliveryRecord('Client B', 'c2', 'Ravi', 'r1', 2, 400, $this->date),
            new DmsDeliveryRecord('Client C', 'c3', 'Sita', 'r2', 4, 500, $this->date),
            new DmsDeliveryRecord('Client D', 'c4', 'Hari', 'r3', 1, 200, $this->date),
        ]);

        $config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'admin', 'dms_password' => 'secret',
            'sync_enabled' => true,
        ]);

        $log = app(DmsSyncService::class)->sync($config, $this->date);

        $this->assertSame('completed', $log->status, (string) $log->error_message);
        $this->assertSame(2, $log->matched_count);          // Ravi's two rows
        $this->assertSame(2, $log->new_count);              // Sita + Hari

        $byClient = DmsSyncedTransaction::where('company_id', $this->company->id)
            ->get()->keyBy('dms_account');
        $this->assertSame('matched', $byClient['Client A']->match_status);
        $this->assertSame('matched', $byClient['Client B']->match_status);
        $this->assertSame('short', $byClient['Client C']->match_status);
        $this->assertSame('unmatched', $byClient['Client D']->match_status);

        $this->assertNotNull($config->fresh()->last_sync_at);
    }

    public function test_rerunning_a_date_is_idempotent(): void
    {
        $ravi = $this->rider('Ravi');
        $this->collection($ravi, 500);
        $this->fakeDms([new DmsDeliveryRecord('Client A', 'c1', 'Ravi', 'r1', 2, 500, $this->date)]);

        $config = DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'admin', 'dms_password' => 'secret', 'sync_enabled' => true,
        ]);

        app(DmsSyncService::class)->sync($config, $this->date);
        app(DmsSyncService::class)->sync($config, $this->date);

        // Second run replaced the first date's rows rather than duplicating them.
        $this->assertSame(1, DmsSyncedTransaction::where('company_id', $this->company->id)
            ->whereDate('dms_date', $this->date)->count());
    }
}
