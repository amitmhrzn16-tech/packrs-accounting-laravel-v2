<?php

namespace Tests\Support;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\ImportBatch;
use App\Models\MoneyCheckSetting;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderSettlementService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A company with two made-up riders, and what a money check reads. */
abstract class MoneyCheckCase extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $owner;

    protected DmsSyncConfig $config;

    protected Staff $ravi;

    protected Staff $sita;

    protected string $base;

    protected int $parcel = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // 9:30 in the evening in Kathmandu.
        $this->at('2026-12-18 15:45:00');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = $this->user('Owner', 'super_admin');
        $this->company = $this->company('Packrs Test');
        $this->base = "/api/companies/{$this->company->id}/money-check";
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', CompanyModule::ACCOUNTING_MODULES, $this->owner);
        CompanyUser::firstOrCreate(['company_id' => $this->company->id, 'user_id' => $this->owner->id], ['role' => 'company_admin']);

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1', 'sync_enabled' => true,
        ]);
        $this->ravi = $this->rider('Ravi Lama');
        $this->sita = $this->rider('Sita Rai');
        Sanctum::actingAs($this->owner);
    }

    protected function at(string $utc): void
    {
        CarbonImmutable::setTestNow($utc);
        Carbon::setTestNow($utc);
    }

    protected function user(string $name, string $role = 'viewer'): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name).'@money-check.example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    protected function company(string $name): Company
    {
        return Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->owner->id, 'timezone' => 'Asia/Kathmandu',
        ]);
    }

    protected function rider(string $name): Staff
    {
        return Staff::create(['company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider', 'is_active' => true, 'created_by' => $this->owner->id]);
    }

    protected function delivered(Staff $rider, string $date, float $cod, array $other = []): DmsRiderAssignment
    {
        $parcel = DmsRiderAssignment::create($other + [
            'company_id' => $this->company->id, 'package_number' => 'P-'.++$this->parcel, 'rider_name' => $rider->name,
            'rider_key' => strtolower($rider->name), 'staff_id' => $rider->id, 'status' => 'Delivered', 'cod_amount' => $cod,
            'assigned_date' => $date, 'delivery_date' => $date, 'is_delivered' => true, 'cod_group' => RiderCodGroup::CASH,
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        app(RiderSettlementService::class)->rebuild($this->config, $date);

        return $parcel;
    }

    protected function entry(Staff $rider, string $date, float $cash, float $fonepay = 0, array $other = []): DailyCollection
    {
        return DailyCollection::create($other + [
            'company_id' => $this->company->id, 'staff_id' => $rider->id, 'date' => $date,
            'cash_in' => $cash, 'fonepay_in' => $fonepay, 'status' => 'approved',
        ]);
    }

    protected function bank(string $name = 'Laxmi Sunrise'): BankAccount
    {
        return BankAccount::create([
            'company_id' => $this->company->id, 'account_name' => $name, 'bank_name' => $name, 'account_number' => '00112233441234', 'opening_balance' => 0,
        ]);
    }

    protected function line(BankAccount $on, string $date, string $text, float $debit, float $credit = 0): BankTransaction
    {
        $batch = ImportBatch::firstOrCreate(['company_id' => $on->company_id, 'file_name' => 'test.csv'], ['file_type' => 'csv', 'imported_by' => $this->owner->id]);

        return BankTransaction::create([
            'company_id' => $on->company_id, 'import_batch_id' => $batch->id, 'bank_account_id' => $on->id,
            'date' => $date, 'description' => $text, 'debit' => $debit, 'credit' => $credit, 'balance' => 0,
        ]);
    }

    /** A statement with a quiet line on every day, so it covers them all. */
    protected function statement(string $from, string $to): BankAccount
    {
        $bank = $this->bank();
        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            $this->line($bank, $day->toDateString(), 'internet bill', 11);
        }

        return $bank;
    }

    protected function switchOn(): void
    {
        MoneyCheckSetting::for($this->company->id)->fill(['enabled' => true, 'requested_at' => now()])->save();
    }

    protected function check(): array
    {
        MoneyCheckSetting::where('company_id', $this->company->id)->update(['requested_at' => now()]);
        $this->artisan('money:check')->assertSuccessful();

        return $this->getJson($this->base)->assertOk()->json();
    }

    /** Everything it reads, as it stands. */
    protected function books(): array
    {
        return collect(['daily_collections', 'daily_cash_payments', 'dms_rider_assignments', 'dms_rider_settlements', 'contra_entries',
            'cod_cashouts', 'bank_transactions', 'bank_matches', 'transactions', 'journal_entries'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toArray()])->all();
    }
}
